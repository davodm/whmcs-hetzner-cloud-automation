<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use LastWall\HetznerCloud\Sync\CatalogSync;
use LastWall\HetznerCloud\Sync\PriceSync;

final class SyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $schema = Capsule::schema();
        foreach (['tblproducts', 'tblproductconfiglinks', 'tblproductconfigoptions', 'tblproductconfigoptionssub', 'tblpricing', PriceSync::TABLE] as $t) {
            $schema->dropIfExists($t);
        }
        $schema->create('tblproducts', function ($t) {
            $t->integer('id')->primary();
            $t->string('servertype')->default('hetznercloud');
            $t->string('configoption2')->default('cx22|CX22');
            $t->string('configoption3')->default('fsn1|Falkenstein');
            $t->integer('hidden')->default(0);
        });
        $schema->create('tblproductconfiglinks', function ($t) {
            $t->integer('gid');
            $t->integer('pid');
        });
        $schema->create('tblproductconfigoptions', function ($t) {
            $t->integer('id')->primary();
            $t->integer('gid');
            $t->string('optionname');
        });
        $schema->create('tblproductconfigoptionssub', function ($t) {
            $t->integer('id')->primary();
            $t->integer('configid');
            $t->string('optionname');
            $t->string('hidden')->default('');
        });
        $schema->create('tblpricing', function ($t) {
            $t->increments('id');
            $t->string('type');
            $t->integer('currency');
            $t->integer('relid');
            $t->decimal('monthly', 10, 2)->default(0);
        });

        Capsule::table('tblproducts')->truncate();
        Capsule::table('tblproducts')->insert(['id' => 3]);
        Capsule::table('tblproductconfiglinks')->insert(['gid' => 1, 'pid' => 3]);
        Capsule::table('tblproductconfigoptions')->insert([
            ['id' => 1, 'gid' => 1, 'optionname' => 'Enable Backup'],
            ['id' => 2, 'gid' => 1, 'optionname' => 'Server Type'],
        ]);
        Capsule::table('tblproductconfigoptionssub')->insert([
            ['id' => 10, 'configid' => 1, 'optionname' => 'Enable Backup'],
            ['id' => 11, 'configid' => 2, 'optionname' => 'cx22|CX22'],
            ['id' => 12, 'configid' => 2, 'optionname' => 'old1|Old'],
        ]);
        Capsule::table('tblpricing')->insert([
            ['type' => 'product', 'currency' => 1, 'relid' => 3, 'monthly' => 6.00],
            ['type' => 'configoptions', 'currency' => 1, 'relid' => 10, 'monthly' => 1.20],
        ]);
    }

    private function typesAt(string $net): void
    {
        $this->api
            ->on('GET server_types', [200, ['server_types' => [[
                'id' => 1, 'name' => 'cx22', 'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => $net]]],
            ]]]])
            ->on('GET pricing', [200, ['pricing' => []]]);
    }

    private function sync(): PriceSync
    {
        \LastWall\HetznerCloud\Catalog\Cache::clear();

        return new PriceSync(hetznercloud_Catalog($this->params));
    }

    public function testFirstRunOnlyRecordsABaseline(): void
    {
        $this->typesAt('4.00');

        $this->assertTrue($this->sync()->run(true)['baseline']);
        $this->assertSame(6.0, (float) Capsule::table('tblpricing')->where('relid', 3)->value('monthly'));
    }

    public function testDryRunReportsWithoutWriting(): void
    {
        $this->typesAt('4.00');
        $this->sync()->run(true);
        $this->api = new FakeHetzner();
        $this->api->install();
        $this->typesAt('5.00');

        $report = $this->sync()->run(false);

        $this->assertSame(25.0, $report['changes'][0]['pct']);
        $this->assertSame(6.0, (float) Capsule::table('tblpricing')->where('relid', 3)->value('monthly'));
    }

    public function testApplyScalesProductAndBackupKeepingMarkup(): void
    {
        $this->typesAt('4.00');
        $this->sync()->run(true);
        $this->api = new FakeHetzner();
        $this->api->install();
        $this->typesAt('5.00');

        $report = $this->sync()->run(true);

        $this->assertTrue($report['changes'][0]['applied']);
        $this->assertSame(7.5, (float) Capsule::table('tblpricing')->where('type', 'product')->value('monthly'));
        $this->assertSame(1.5, (float) Capsule::table('tblpricing')->where('relid', 10)->value('monthly'));
        $this->assertSame([], $this->sync()->run(true)['changes'], 'snapshot moved forward');
    }

    public function testHugeChangeIsHeldForReview(): void
    {
        $this->typesAt('4.00');
        $this->sync()->run(true);
        $this->api = new FakeHetzner();
        $this->api->install();
        $this->typesAt('10.00');

        $report = $this->sync()->run(true, 25.0);

        $this->assertTrue($report['changes'][0]['held']);
        $this->assertFalse($report['changes'][0]['applied']);
        $this->assertSame(6.0, (float) Capsule::table('tblpricing')->where('type', 'product')->value('monthly'));
    }

    public function testCatalogSyncHidesRetiredItemsButNotWhenApiFails(): void
    {
        $api = fn (array $types) => $this->api
            ->on('GET server_types', [200, ['server_types' => $types]])
            ->on('GET locations', [200, ['locations' => [['id' => 1, 'name' => 'fsn1']]]])
            ->on('GET images', [200, ['images' => [['id' => 1, 'name' => 'ubuntu-24.04', 'type' => 'system']]]]);

        $api([['id' => 1, 'name' => 'cx22', 'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '4']]]],
            ['id' => 2, 'name' => 'old1', 'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '4']]]]]);
        \LastWall\HetznerCloud\Catalog\Cache::clear();
        (new CatalogSync(hetznercloud_Catalog($this->params)))->run(true);

        // Hetzner retires old1.
        $this->api = new FakeHetzner();
        $this->api->install();
        $api([['id' => 1, 'name' => 'cx22', 'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '4']]]]]);
        \LastWall\HetznerCloud\Catalog\Cache::clear();
        $report = (new CatalogSync(hetznercloud_Catalog($this->params)))->run(true);

        $this->assertSame(['old1'], $report['removed']['types']);
        $this->assertSame('on', Capsule::table('tblproductconfigoptionssub')->find(12)->hidden);
        $this->assertSame('', Capsule::table('tblproductconfigoptionssub')->find(11)->hidden);

        // Outage: everything empty, nothing may be hidden.
        Capsule::table('tblproductconfigoptionssub')->update(['hidden' => '']);
        $this->api = new FakeHetzner();
        $this->api->install();
        $this->api->on('GET server_types', [500, ['error' => ['code' => 'server_error', 'message' => 'x']]]);
        \LastWall\HetznerCloud\Catalog\Cache::clear();
        $report = (new CatalogSync(hetznercloud_Catalog($this->params)))->run(true);

        $this->assertFalse($report['ok']);
        $this->assertSame(0, Capsule::table('tblproductconfigoptionssub')->where('hidden', 'on')->count());
    }
}
