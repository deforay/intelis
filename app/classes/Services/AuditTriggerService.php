<?php

namespace App\Services;

use App\Registries\ContainerRegistry;

/**
 * Audit Trail v2 — trigger generator.
 *
 * Builds (but does not execute) the per-form `<form>_audit_ai/au/bd` triggers
 * that capture every insert/update/delete on a tracked form_* table into the
 * generic `audit_log` JSON table. Every trigger is derived entirely from the
 * live form schema (`information_schema`) — there is no hand-maintained column
 * list anywhere. "Update a trigger" reduces to "re-run the generator."
 *
 * MySQL 8 cannot capture a row generically in a trigger (no NEW.*, no row→JSON
 * builtin, no dynamic SQL in triggers), so the column list lives in JSON_OBJECT
 * args inside the trigger body — but it is machine-emitted from the current
 * schema, never written or maintained by a human.
 *
 * STATUS — STEP 1 of the v2 build (additive, non-destructive). This service
 * exists and works in isolation but NO live trigger is created/dropped from it
 * yet. The upgrade-flow wiring that calls `buildTriggersFor()` / executes the
 * SQL lands in a later step, and the cutover that drops the legacy
 * `<form>_data__ai/au/bd` triggers and switches capture to `audit_log` lands in
 * the cutover step. The full plan is kept in the maintainer's notes, outside
 * the repository by design.
 *
 * Why two trigger name conventions:
 *   - Legacy (still recognised here so the upgrade flow's drop-all step
 *     retires them on the first v2-aware upgrade):
 *       `<form>_data__ai`, `<form>_data__au`, `<form>_data__bd`
 *     — historically emitted by the retired `bin/setup/fix-audit-tables.php`
 *     and the obsolete `sql/audit-triggers.sql`, both of which wrote into the
 *     per-form columnar `audit_form_*` tables (those tables are drained and
 *     dropped by `run-once/prune-legacy-audit-tables.php`).
 *   - v2 (this generator):
 *       `<form>_audit_ai`, `<form>_audit_au`, `<form>_audit_bd`
 *     writing into the generic `audit_log` table with a JSON snapshot.
 *   Distinct names so v2 triggers can be created without colliding with the
 *   legacy ones (drop-legacy / create-new orchestrated by the upgrade flow).
 */
final class AuditTriggerService
{
    /** The single staging table that all v2 triggers insert into. */
    public const string AUDIT_TABLE = 'audit_log';

    /** v2 trigger name template: <form>_audit_<suffix>. */
    public const array SUFFIXES = ['ai', 'au', 'bd'];

    /** Legacy trigger name template (for the cutover's drop step). */
    public const array LEGACY_SUFFIXES = ['ai', 'au', 'bd'];

    /**
     * Reception-date fallback trigger names: <form>_receipt_<suffix>.
     *
     * Not audit triggers, but installed and dropped with them so they share the
     * same upgrade lifecycle and the same bounded lock wait. See
     * {@see LabReceiptService} for the rule itself.
     */
    public const array RECEIPT_SUFFIXES = ['bi', 'bu'];

    /**
     * Non-form tables we also audit, as table => primary key.
     *
     * These predate the form-centric v1 design: the old columnar `_data__`
     * triggers covered them, but the v2 cutover only dropped legacy triggers for
     * the tracked FORM tables — so these tables' legacy `_data__` triggers were
     * orphaned and left in place. They kept working until a later `ADD COLUMN`
     * desynced the fixed-column legacy INSERT (e.g. `user_details.testing_lab_id`
     * in 5.5.16 → MySQL error 1136 on every user update).
     *
     * Listing them here brings them under {@see trackedTables()}, so the deploy
     * reset drops the legacy triggers and (re)builds column-safe JSON triggers
     * from live schema — a schema change can never desync them again.
     *
     * @var array<string,string>
     */
    public const array EXTRA_AUDITED_TABLES = [
        'user_details' => 'user_id',
        // A sample's per-test rows: the tests are as much its history as the sample
        // row is. The archive files them with their sample (AuditArchiveService).
        'tb_tests' => 'tb_test_id',
        'covid19_tests' => 'test_id',
        'generic_test_results' => 'test_id',
    ];

    /**
     * Per-table columns whose VALUE must never be stored raw in audit_log. In the
     * JSON snapshot they are fingerprinted with SHA2(..,256) instead of copied:
     * the fingerprint still changes exactly when the credential changes (so
     * rotations/resets stay fully auditable), but the audit trail — and every
     * archive file, backup and sync derived from it — never carries a usable
     * secret. `api_token` is a live plaintext bearer credential; `password` is a
     * hash we still don't want to accumulate historically.
     *
     * @var array<string,list<string>>
     */
    public const array SENSITIVE_COLUMNS = [
        'user_details' => ['api_token', 'api_token_previous', 'password'],
    ];

    /**
     * Columns an update may change without writing an audit row: sync and
     * dispatch bookkeeping, not anything a person entered.
     *
     * A results send flips data_sync 0 -> 2 -> 1 and sets result_sent_to_source,
     * and each of those UPDATEs copied the whole row into audit_log. Older lab
     * releases also rewrote every pulled request on every pull, changing only
     * last_modified_datetime and form_attributes. One lab held up to 551
     * snapshots per sample and a 24 GB audit_log against a 76 MB form_vl. The
     * flags are not lost: the next audited change snapshots the whole row,
     * flags included. An UPDATE that changes nothing at all is skipped too.
     */
    public const array UNAUDITED_UPDATE_COLUMNS = [
        'data_sync',
        'result_sent_to_source',
        'result_sent_to_source_datetime',
        'last_modified_datetime',
        'vldash_sync',
        'recency_sync',
        // user_details: written once a day while a client still calls with the token before.
        'api_token_previous_last_used',
    ];

    public function __construct(private DatabaseService $db) {}

    public static function instance(): self
    {
        return ContainerRegistry::get(self::class);
    }

    /**
     * (form_table, primary_key) pairs we audit. Scoped to the existing
     * TestsService test forms in v1 (a registry-driven generic version is
     * explicitly deferred — YAGNI). Form_vl appears twice in TestsService
     * (vl + recency) — deduped here so we don't try to create the same trigger
     * twice. Filtered to tables that actually exist on this instance (so a
     * minimal install without e.g. form_hepatitis is fine).
     *
     * @return list<array{table:string, pk:string}>
     */
    public function trackedForms(): array
    {
        $seen = [];
        $out = [];
        foreach (TestsService::getTestTypes() as $meta) {
            $table = $meta['tableName'] ?? null;
            $pk = $meta['primaryKey'] ?? null;
            if (!is_string($table) || !is_string($pk) || $table === '' || $pk === '' || isset($seen[$table])) {
                continue;
            }
            $seen[$table] = true;
            if ($this->tableExists($table)) {
                $out[] = ['table' => $table, 'pk' => $pk];
            }
        }
        return $out;
    }

    /**
     * Every (table, pk) pair the audit triggers manage: the test-form tables
     * ({@see trackedForms()}) plus {@see EXTRA_AUDITED_TABLES}. Deduped (an extra
     * table that is also a form is not doubled) and filtered to tables that exist
     * on this instance. This is what the trigger reset iterates.
     *
     * @return list<array{table:string, pk:string}>
     */
    public function trackedTables(): array
    {
        $out  = $this->trackedForms();
        $seen = [];
        foreach ($out as $f) {
            $seen[$f['table']] = true;
        }
        foreach (self::EXTRA_AUDITED_TABLES as $table => $pk) {
            if (!isset($seen[$table]) && $this->tableExists($table)) {
                $out[] = ['table' => $table, 'pk' => $pk];
                $seen[$table] = true;
            }
        }
        return $out;
    }

    /** Whether the v2 staging table (`audit_log`) has been created (5.5.3 migration). */
    public function auditLogReady(): bool
    {
        return $this->tableExists(self::AUDIT_TABLE);
    }

    /** Ordered column names for a form table, read from live information_schema. */
    public function getFormColumns(string $formTable): array
    {
        $rows = $this->db->rawQuery(
            "SELECT COLUMN_NAME
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = ?
              ORDER BY ORDINAL_POSITION",
            [$formTable]
        );
        return array_map(static fn($r) => (string) $r['COLUMN_NAME'], $rows ?: []);
    }

    public function newTriggerName(string $formTable, string $suffix): string
    {
        return "{$formTable}_audit_{$suffix}";
    }

    public function legacyTriggerName(string $formTable, string $suffix): string
    {
        return "{$formTable}_data__{$suffix}";
    }

    /**
     * Every legacy `_data__` trigger still present, found by asking the database
     * rather than by iterating a list of tables.
     *
     * The v2 cutover retired legacy triggers table by table, walking
     * {@see trackedTables()}. Anything holding legacy triggers that is not on
     * that list was therefore never reached, and no later run reaches it either
     * — the sweep keeps visiting the same tables and keeps missing the same
     * orphans. {@see EXTRA_AUDITED_TABLES} was how that got patched last time,
     * one name at a time, after each orphan was found the hard way.
     *
     * Discovery ends that: whatever is actually in the schema gets dropped,
     * including triggers on tables this version has never heard of, tables a
     * migration renamed out from under them, and modules retired releases ago.
     * A trigger nothing maintains is worse than no trigger — it keeps writing to
     * the old columnar shape until an ADD COLUMN desyncs the fixed-column INSERT
     * and every write to that table starts failing with error 1136.
     *
     * @return list<array{trigger:string, table:string}>
     */
    public function findLegacyTriggers(): array
    {
        // Matched on the suffix set rather than a bare LIKE '%_data__%' so a
        // table legitimately named something_data__foo cannot have unrelated
        // triggers swept up by a pattern that was only meant to catch ours.
        $names = array_map(
            fn(string $suffix): string => '%_data__' . $suffix,
            self::LEGACY_SUFFIXES
        );

        $placeholders = implode(' OR ', array_fill(0, count($names), 'TRIGGER_NAME LIKE ?'));

        $rows = $this->db->rawQuery(
            "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE
               FROM information_schema.TRIGGERS
              WHERE TRIGGER_SCHEMA = DATABASE()
                AND ({$placeholders})
              ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME",
            $names
        );

        return array_map(
            static fn($r): array => [
                'trigger' => (string) $r['TRIGGER_NAME'],
                'table'   => (string) $r['EVENT_OBJECT_TABLE'],
            ],
            $rows ?: []
        );
    }

    /** DROP for one legacy trigger addressed by name, for orphans with no tracked table. */
    public function buildDropLegacyTriggerByName(string $trigger): string
    {
        return 'DROP TRIGGER IF EXISTS ' . $this->qIdent($trigger);
    }

    /**
     * Generate the DROP + CREATE TRIGGER statements for one form table — the
     * three v2 triggers (after-insert, after-update, before-delete), each
     * preceded by its own `DROP TRIGGER IF EXISTS` so re-running the generator
     * is idempotent. Statements are returned individually (one statement per
     * array element) so the caller controls execution (and so each CREATE
     * TRIGGER block is a single statement — the BEGIN…END body must be sent
     * intact, not split on `;`).
     *
     * @return list<string>
     */
    public function buildTriggersFor(string $formTable, string $pk): array
    {
        $cols = $this->getFormColumns($formTable);
        if ($cols === []) {
            return [];
        }

        $form  = $this->qIdent($formTable);
        $pkQ   = $this->qIdent($pk);
        $audit = $this->qIdent(self::AUDIT_TABLE);
        $formLit = $this->qLit($formTable);

        // Columns to fingerprint rather than store raw (credentials/secrets).
        $sensitive = array_flip(self::SENSITIVE_COLUMNS[$formTable] ?? []);

        // `lockingRead` picks a locking read for the revision lookup below. It is on
        // wherever a revision for the record can already exist, and off for the insert
        // trigger, where it would buy nothing: a fresh auto-increment primary key gives
        // every concurrent insert its own record_id, so two of them can never compute
        // the same revision. Leaving it off there also keeps concurrent inserts from
        // contending on a gap lock none of them needs.
        $defs = [
            ['suffix' => 'ai', 'timing' => 'AFTER INSERT',  'row' => 'NEW', 'action' => 'insert', 'lockingRead' => false],
            ['suffix' => 'au', 'timing' => 'AFTER UPDATE',  'row' => 'NEW', 'action' => 'update', 'lockingRead' => true],
            ['suffix' => 'bd', 'timing' => 'BEFORE DELETE', 'row' => 'OLD', 'action' => 'delete', 'lockingRead' => true],
        ];

        $changed = $this->buildChangedCondition($cols);

        $statements = [];
        foreach ($defs as $d) {
            $trigQ      = $this->qIdent($this->newTriggerName($formTable, $d['suffix']));
            $actionLit  = $this->qLit($d['action']);
            $rowAlias   = $d['row'];
            $lockClause = $d['lockingRead'] ? "\n     FOR UPDATE" : '';

            // JSON_OBJECT('col_name', NEW.`col_name`, …)  — built from the live
            // form column list. Same column list for INSERT/UPDATE (NEW) and
            // DELETE (OLD); only the row alias differs.
            $pairs = [];
            foreach ($cols as $col) {
                $valueExpr = $rowAlias . '.' . $this->qIdent($col);
                if (isset($sensitive[$col])) {
                    $valueExpr = 'SHA2(' . $valueExpr . ', 256)';
                }
                $pairs[] = '    ' . $this->qLit($col) . ', ' . $valueExpr;
            }
            $jsonObject = implode(",\n", $pairs);

            $statements[] = "DROP TRIGGER IF EXISTS {$trigQ}";

            // Only the update trigger can see a row that did not change. With no
            // column left to compare, every update is audited, as before.
            $open = $close = '';
            if ($d['action'] === 'update' && $changed !== '') {
                $open = "\n  IF {$changed} THEN";
                $close = "\n  END IF;";
            }

            // The BEGIN…END body intentionally contains inner semicolons; the
            // caller must dispatch this as a SINGLE statement (e.g. via
            // mysqli::query) rather than splitting on `;`. No DELIMITER tricks
            // are needed at the API layer — only the mysql CLI requires those.
            //
            // The revision lookup is a LOCKING read (see `lockingRead` above), and it
            // has to be. A plain SELECT is a consistent read served from the
            // transaction's snapshot, so a writer whose snapshot predates a competing
            // commit computes a revision that is already taken, and `u_rec_rev` --
            // UNIQUE on (form_table, record_id, revision) -- rejects the INSERT. That
            // error surfaces from inside the trigger, which fails the UPDATE that fired
            // it and rolls the caller back: the write is lost, reported as a database
            // error unrelated to anything the caller did. It needs a reader before the
            // writer to bite, which is exactly the shape of api/*/save-request.php --
            // it looks the sample up, then updates it.
            //
            // FOR UPDATE reads the latest committed row instead of the snapshot, so the
            // second writer sees the revision the first one took. The lock is on
            // `audit_log`, never on the form table, and the index takes it straight to
            // the record's last revision: four locks scoped to that one record, whether
            // it has five revisions or four hundred.
            //
            // Only positive revisions count. Rows moved over from a legacy audit_form_*
            // table carry their old revision negated (AuditArchiveService::
            // moveLegacyTableToAuditLog()). Counted, a record holding only those would
            // number its next live revision zero or below: onto a moved row's key,
            // which fails the save, or into the range the drain treats as moved.
            $statements[] = <<<SQL
CREATE TRIGGER {$trigQ} {$d['timing']} ON {$form}
FOR EACH ROW
BEGIN
  DECLARE next_rev INT;{$open}
  SELECT COALESCE(MAX(`revision`),0)+1 INTO next_rev
    FROM {$audit}
   WHERE `form_table` = {$formLit}
     AND `record_id`  = {$rowAlias}.{$pkQ}
     AND `revision` > 0{$lockClause};
  INSERT INTO {$audit}
    (`form_table`, `record_id`, `revision`, `action`, `dt_datetime`, `row_data`)
  VALUES (
    {$formLit},
    {$rowAlias}.{$pkQ},
    next_rev,
    {$actionLit},
    NOW(),
    JSON_OBJECT(
{$jsonObject}
    )
  );{$close}
END
SQL;
        }

        return [...$statements, ...$this->buildReceiptTriggersFor($formTable, $cols)];
    }

    /**
     * `NOT (CAST(OLD.c AS BINARY) <=> CAST(NEW.c AS BINARY)) OR ...` over every
     * column an update is audited for, or '' when there is none. `<=>` treats two
     * NULLs as equal and NULL against a value as a change, so a column that is
     * cleared is still audited. The casts compare bytes: the tables' collation
     * ignores case and accents, so a plain `<=>` reads Jose -> José as no change.
     *
     * @param list<string> $cols
     */
    private function buildChangedCondition(array $cols): string
    {
        $skip = array_flip(self::UNAUDITED_UPDATE_COLUMNS);
        $tests = [];
        foreach ($cols as $col) {
            if (!isset($skip[$col])) {
                $c = $this->qIdent($col);
                $tests[] = "NOT (CAST(OLD.{$c} AS BINARY) <=> CAST(NEW.{$c} AS BINARY))";
            }
        }
        return implode("\n     OR ", $tests);
    }

    /**
     * DROP + CREATE for the reception-date fallback triggers on one table, or
     * nothing when the table lacks a column the rule reads (user_details, or a
     * form on an instance whose schema predates one of them).
     *
     * BEFORE triggers, so the value is part of the row as written: the audit
     * trigger that fires after it records the filled date, and there is no second
     * write. Filling an empty column is the whole body. It never overwrites a
     * value, and it has no SIGNAL, so it cannot make a save fail.
     *
     * @param list<string>|null $cols live column list, when the caller already has it
     * @return list<string>
     */
    public function buildReceiptTriggersFor(string $formTable, ?array $cols = null): array
    {
        $cols ??= $this->getFormColumns($formTable);
        if (!LabReceiptService::appliesTo($cols)) {
            return [];
        }

        $form = $this->qIdent($formTable);
        $received = $this->qIdent(LabReceiptService::RECEIVED_COLUMN);
        $collected = $this->qIdent(LabReceiptService::COLLECTED_COLUMN);
        $condition = LabReceiptService::needsFallbackSql('NEW');

        $statements = [];
        foreach (['bi' => 'BEFORE INSERT', 'bu' => 'BEFORE UPDATE'] as $suffix => $timing) {
            $trigQ = $this->qIdent($this->receiptTriggerName($formTable, $suffix));
            $statements[] = "DROP TRIGGER IF EXISTS {$trigQ}";
            $statements[] = <<<SQL
CREATE TRIGGER {$trigQ} {$timing} ON {$form}
FOR EACH ROW
BEGIN
  IF {$condition} THEN
    SET NEW.{$received} = NEW.{$collected};
  END IF;
END
SQL;
        }

        return $statements;
    }

    public function receiptTriggerName(string $formTable, string $suffix): string
    {
        return "{$formTable}_receipt_{$suffix}";
    }

    /**
     * DROP statements for the legacy `<form>_data__*` triggers. The cutover
     * step uses this to retire the old columnar-audit triggers in favor of
     * the v2 ones. Idempotent (`IF EXISTS`).
     *
     * @return list<string>
     */
    public function buildDropLegacyTriggers(string $formTable): array
    {
        $out = [];
        foreach (self::LEGACY_SUFFIXES as $suffix) {
            $out[] = 'DROP TRIGGER IF EXISTS ' . $this->qIdent($this->legacyTriggerName($formTable, $suffix));
        }
        return $out;
    }

    /**
     * DROP statements for v2 triggers (useful for the upgrade-time "drop before
     * migrations" step and for clean re-runs of the generator).
     *
     * @return list<string>
     */
    public function buildDropTriggersFor(string $formTable): array
    {
        $out = [];
        foreach (self::SUFFIXES as $suffix) {
            $out[] = 'DROP TRIGGER IF EXISTS ' . $this->qIdent($this->newTriggerName($formTable, $suffix));
        }
        foreach (self::RECEIPT_SUFFIXES as $suffix) {
            $out[] = 'DROP TRIGGER IF EXISTS ' . $this->qIdent($this->receiptTriggerName($formTable, $suffix));
        }
        return $out;
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->db->rawQueryValue(
            "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
            [$table]
        );
    }

    private function qIdent(string $id): string
    {
        return '`' . str_replace('`', '``', $id) . '`';
    }

    private function qLit(string $s): string
    {
        return "'" . str_replace("'", "''", $s) . "'";
    }
}
