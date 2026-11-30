<?php

declare(strict_types=1);

namespace Tests\Unit\InterfaceApi;

use App\Services\InterfaceApi\InterfaceFacilityAccessService;
use PHPUnit\Framework\TestCase;

/**
 * The policy alone. canManage() with a real session, and the action page refusing
 * each modifying action for another lab, are driven in
 * Tests\Integration\InterfaceConnectionAccessTest.
 */
final class InterfaceFacilityAccessServiceTest extends TestCase
{
    public function testLocalLisCanManageOnlyConfiguredTestingLab(): void
    {
        self::assertTrue(InterfaceFacilityAccessService::policyAllows(
            101,
            true,
            true,
            101,
            false,
            0,
            false,
            [202]
        ));
        self::assertFalse(InterfaceFacilityAccessService::policyAllows(
            202,
            true,
            true,
            101,
            false,
            0,
            true,
            [202]
        ));
    }

    public function testCloudLisOperatorCanManageOnlyAssignedTestingLab(): void
    {
        self::assertTrue(InterfaceFacilityAccessService::policyAllows(
            101,
            true,
            false,
            0,
            true,
            101,
            false,
            [202]
        ));
        self::assertFalse(InterfaceFacilityAccessService::policyAllows(
            202,
            true,
            false,
            0,
            true,
            101,
            false,
            [202]
        ));
    }

    public function testCentralAdministratorCanManageAuthorizedTestingLabs(): void
    {
        self::assertTrue(InterfaceFacilityAccessService::policyAllows(
            202,
            true,
            false,
            0,
            false,
            0,
            false,
            [202]
        ));
        self::assertTrue(InterfaceFacilityAccessService::policyAllows(
            303,
            true,
            false,
            0,
            false,
            0,
            true,
            []
        ));
        self::assertFalse(InterfaceFacilityAccessService::policyAllows(
            404,
            true,
            false,
            0,
            false,
            0,
            false,
            [202]
        ));
    }

    public function testNonTestingFacilityNeverGetsConnectionManagement(): void
    {
        self::assertFalse(InterfaceFacilityAccessService::policyAllows(
            101,
            false,
            false,
            0,
            false,
            0,
            true,
            [101]
        ));
    }
}
