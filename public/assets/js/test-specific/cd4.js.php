<script type="text/javascript">
    function showPatientList() {
        $("#showEmptyResult").hide();
        if (String($("#artPatientNo").val() ?? '').trim() != '') {
            $.post("/cd4/requests/search-patients.php", {
                    artPatientNo: String($("#artPatientNo").val() ?? '').trim()
                },
                function(data) {
                    if (parseInt(data) >= 1) {
                        showModal('/cd4/requests/patient-modal.php?artNo=' + encodeURIComponent(String($("#artPatientNo").val() ?? '').trim()), 1200, 520);
                    } else {
                        $("#showEmptyResult").show();
                    }
                }).fail(function(jqXHR, textStatus, errorThrown) {
                    if (typeof reportError === 'function') {
                        reportError('CD4 patient search failed: ' + textStatus + ' ' + errorThrown, { type: 'ajax_error', context: 'Status: ' + (jqXHR.status || '') + '\nResponse: ' + String(jqXHR.responseText || '').substring(0, 2000) });
                    }
                });
        }
    }
</script>
