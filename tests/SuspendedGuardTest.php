<?php

use Illuminate\Database\Capsule\Manager as Capsule;

final class SuspendedGuardTest extends TestCase
{
    public function testOnlyActiveServicesMayBeChanged(): void
    {
        $this->assertTrue(hetznercloud_ServiceIsActive($this->params));

        foreach (['Suspended', 'Pending', 'Terminated', 'Cancelled'] as $status) {
            Capsule::table('tblhosting')->where('id', 7)->update(['domainstatus' => $status]);
            $this->assertFalse(hetznercloud_ServiceIsActive($this->params), $status);
        }
    }

    public function testUnknownServiceIsNotActive(): void
    {
        $this->assertFalse(hetznercloud_ServiceIsActive(['serviceid' => 999]));
    }
}
