<?php

declare(strict_types=1);

namespace Atk4\Data\Tests;

use Atk4\Data\Model\AggregateModel;
use Atk4\Data\Model\Scope;
use Atk4\Data\Model\Scope\Condition;
use Atk4\Data\Persistence\Sql\Mysql\Connection as MysqlConnection;
use Atk4\Data\Schema\TestCase;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

class ModelAggregateTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->setDb([
            'client' => [
                // allow of migrator to create all columns
                ['name' => 'Vinny', 'surname' => null, 'order' => 21],
                ['name' => 'Zoe'],
            ],
            'invoice' => [
                ['client_id' => 1, 'name' => 'chair purchase', 'amount' => 4.0],
                ['client_id' => 1, 'name' => 'table purchase', 'amount' => 15.0],
                ['client_id' => 2, 'name' => 'chair purchase', 'amount' => 4.0],
            ],
            'payment' => [
                ['client_id' => 1, 'name' => 'prepay', 'amount' => 10.0],
                ['client_id' => 2, 'name' => 'full pay', 'amount' => 4.0],
            ],
        ]);
    }

    /**
     * TODO when aggregating on ID field, we can assume uniqueness, and any other model field
     * should NOT be needed to be added to GROUP BY explicitly.
     */
    private static function fixAllNonAggregatedFieldsInGroupBy(AggregateModel $model): void
    {
        $model->setGroupBy(['client']);
    }

    protected function createInvoice(): Model\Invoice
    {
        $invoice = new Model\Invoice($this->db);
        $invoice->getReference('client_id')->addTitle();

        return $invoice;
    }

    protected function createInvoiceAggregate(): AggregateModel
    {
        return new AggregateModel($this->createInvoice());
    }

    public function testGroupBy(): void
    {
        $aggregate = $this->createInvoiceAggregate();

        $aggregate->setGroupBy(['client_id'], [
            'c' => ['expr' => 'count(*)', 'type' => 'bigint'],
        ]);

        self::assertSameExportUnordered([
            ['client_id' => 1, 'c' => 2],
            ['client_id' => 2, 'c' => 1],
        ], $aggregate->export());
    }

    public function testGroupSelect(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'c' => ['expr' => 'count(*)', 'type' => 'bigint'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        self::assertSameExportUnordered([
            ['client' => 'Vinny', 'client_id' => 1, 'c' => 2],
            ['client' => 'Zoe', 'client_id' => 2, 'c' => 1],
        ], $aggregate->export());
    }

    public function testGroupSelect2(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        self::assertSameExportUnordered([
            ['client' => 'Vinny', 'client_id' => 1, 'amount' => 19.0],
            ['client' => 'Zoe', 'client_id' => 2, 'amount' => 4.0],
        ], $aggregate->export());
    }

    public function testGroupSelect3(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $skipPercentileTest = $this->getDatabasePlatform() instanceof AbstractMySQLPlatform && (MysqlConnection::isServerMariaDb($this->getConnection())
                ? version_compare($this->getConnection()->getServerVersion(), '10.6') < 0
                : version_compare($this->getConnection()->getServerVersion(), '8.0') < 0);

        $aggregate->setGroupBy(['client_id'], [
            'c' => ['expr' => 'count([amount])', 'type' => 'integer'],
            's' => ['expr' => 'sum([amount])', 'type' => 'atk4_money'],
            'avg' => ['expr' => 'avg([amount])', 'type' => 'atk4_money'],
            'min' => ['expr' => 'min([amount])', 'type' => 'atk4_money'],
            'max' => ['expr' => 'max([amount])', 'type' => 'atk4_money'],
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'], // same as `s`, but reuse name `amount`
            'median' => ['expr' => $skipPercentileTest ? 'case when count([amount]) = 1 then 4 else 9.5 end' : $this->getConnection()->dsql()->fxMedian($aggregate->table->getField('amount')), 'type' => 'atk4_money'],
            'pl' => ['expr' => $skipPercentileTest ? 'case when count([amount]) = 1 then 4 else 6.2 end' : $this->getConnection()->dsql()->fxPercentile($aggregate->table->getField('amount'), 0.2), 'type' => 'atk4_money'],
            'pm' => ['expr' => $skipPercentileTest ? 'case when count([amount]) = 1 then 4 else 9.5 end' : $this->getConnection()->dsql()->fxPercentile($aggregate->table->getField('amount'), 0.5), 'type' => 'atk4_money'],
            'ph' => ['expr' => $skipPercentileTest ? 'case when count([amount]) = 1 then 4 else 12.8 end' : $this->getConnection()->dsql()->fxPercentile($aggregate->table->getField('amount'), 0.8), 'type' => 'atk4_money'],
            'stdev_pop' => ['expr' => $this->getConnection()->dsql()->fxStdev($aggregate->table->getField('amount'), false), 'type' => 'atk4_money'],
            'stdev_samp' => ['expr' => $this->getConnection()->dsql()->fxStdev($aggregate->table->getField('amount')), 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        self::assertSameExportUnordered([
            [
                'client' => 'Vinny',
                'client_id' => 1,
                'c' => 2,
                's' => 19.0,
                'avg' => 9.5,
                'min' => 4.0,
                'max' => 15.0,
                'amount' => 19.0,
                'median' => 9.5,
                'pl' => 6.2,
                'pm' => 9.5,
                'ph' => 12.8,
                'stdev_pop' => 5.5,
                'stdev_samp' => 7.7782,
            ],
            [
                'client' => 'Zoe',
                'client_id' => 2,
                'c' => 1,
                's' => 4.0,
                'avg' => 4.0,
                'min' => 4.0,
                'max' => 4.0,
                'amount' => 4.0,
                'median' => 4.0,
                'pl' => 4.0,
                'pm' => 4.0,
                'ph' => 4.0,
                'stdev_pop' => 0.0,
                'stdev_samp' => null,
            ],
        ], $aggregate->export());
    }

    public function testGroupSelectExpression(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->table->getReference('client_id')->addField('order'); // @phpstan-ignore method.notFound
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            's' => ['expr' => 'sum([amount])', 'type' => 'atk4_money'],
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
            'sum_hasone' => ['expr' => 'sum([order])', 'type' => 'bigint'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->addExpression('double', ['expr' => '[s] + [amount]', 'type' => 'atk4_money']);

        self::assertSameExportUnordered([
            ['client' => 'Vinny', 'client_id' => 1, 's' => 19.0, 'amount' => 19.0, 'sum_hasone' => 42, 'double' => 38.0],
            ['client' => 'Zoe', 'client_id' => 2, 's' => 4.0, 'amount' => 4.0, 'sum_hasone' => null, 'double' => 8.0],
        ], $aggregate->export());
    }

    public function testGroupSelectCondition(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');
        $aggregate->table->addCondition('name', 'chair purchase');

        $aggregate->setGroupBy(['client_id'], [
            's' => ['expr' => 'sum([amount])', 'type' => 'atk4_money'],
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->addExpression('double', ['expr' => '[s] + [amount]', 'type' => 'atk4_money']);

        self::assertSameExportUnordered([
            ['client' => 'Vinny', 'client_id' => 1, 's' => 4.0, 'amount' => 4.0, 'double' => 8.0],
            ['client' => 'Zoe', 'client_id' => 2, 's' => 4.0, 'amount' => 4.0, 'double' => 8.0],
        ], $aggregate->export());
    }

    public function testGroupSelectCondition2(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            's' => ['expr' => 'sum([amount])', 'type' => 'atk4_money'],
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->addExpression('double', ['expr' => '[s] + [amount]', 'type' => 'atk4_money']);
        $aggregate->addCondition(
            'double',
            '>',
            10
        );

        self::assertSame([
            ['client' => 'Vinny', 'client_id' => 1, 's' => 19.0, 'amount' => 19.0, 'double' => 38.0],
        ], $aggregate->export());
    }

    public function testGroupSelectCondition3(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            's' => ['expr' => 'sum([amount])', 'type' => 'atk4_money'],
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->addExpression('double', ['expr' => '[s] + [amount]', 'type' => 'atk4_money']);
        $aggregate->addCondition(
            'double',
            38
        );

        self::assertSame([
            ['client' => 'Vinny', 'client_id' => 1, 's' => 19.0, 'amount' => 19.0, 'double' => 38.0],
        ], $aggregate->export());
    }

    public function testGroupSelectCondition4(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            's' => ['expr' => 'sum([amount])', 'type' => 'atk4_money'],
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->addExpression('double', ['expr' => '[s] + [amount]', 'type' => 'atk4_money']);
        $aggregate->addCondition('client_id', 2);

        self::assertSame([
            ['client' => 'Zoe', 'client_id' => 2, 's' => 4.0, 'amount' => 4.0, 'double' => 8.0],
        ], $aggregate->export());
    }

    public function testGroupSelectScope(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $scope = Scope::createAnd(new Condition('client_id', 2), new Condition('amount', 4));
        $aggregate->addCondition($scope);

        self::assertSame([
            ['client' => 'Zoe', 'client_id' => 2, 'amount' => 4.0],
        ], $aggregate->export());
    }

    public function testGroupSelectRef(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'c' => ['expr' => 'count(*)', 'type' => 'bigint'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->hasOne('client_id', ['model' => [Model\Invoice::class]]);

        self::assertSame(1, $aggregate->loadBy('client', 'Vinny')->ref('client_id')->id);
        self::assertSame(2, $aggregate->loadBy('client', 'Zoe')->ref('client_id')->id);
        $aggregate->table->addCondition('client', 'Zoe');
        self::assertSame(2, $aggregate->ref('client_id')->loadOne()->id);
    }

    public function testGroupOrderSql(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $aggregate->setOrder('client_id', 'asc');

        $this->assertSameSql(
            'select `client`, `client_id`, sum(`amount`) `amount` from (select `id`, `client_id`, `name`, `amount`, (select `name` from `client` `_c_2bfe9d72a4aa` where `id` = `invoice`.`client_id`) `client` from `invoice`) `_tm` group by `client_id`, `client` order by `client_id`',
            $aggregate->action('select')->render()[0]
        );

        // TODO subselect should not select "client" field
        $aggregate->removeField('client');
        $aggregate->groupByFields = array_filter($aggregate->groupByFields, static fn ($v) => $v !== 'client');
        $this->assertSameSql(
            'select `client_id`, sum(`amount`) `amount` from (select `id`, `client_id`, `name`, `amount`, (select `name` from `client` `_c_2bfe9d72a4aa` where `id` = `invoice`.`client_id`) `client` from `invoice`) `_tm` group by `client_id` order by `client_id`',
            $aggregate->action('select')->render()[0]
        );
    }

    public function testGroupLimit(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);
        $aggregate->setLimit(1);
        $aggregate->setOrder('client_id', 'asc');

        self::assertSame([
            ['client' => 'Vinny', 'client_id' => 1, 'amount' => 19.0],
        ], $aggregate->export());
    }

    public function testGroupLimit2(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);
        $aggregate->setLimit(2, 1);
        $aggregate->setOrder('client_id', 'asc');

        self::assertSame([
            ['client' => 'Zoe', 'client_id' => 2, 'amount' => 4.0],
        ], $aggregate->export());
    }

    public function testGroupCountSql(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->addField('client');

        $aggregate->setGroupBy(['client_id'], [
            'amount' => ['expr' => 'sum([])', 'type' => 'atk4_money'],
        ]);
        self::fixAllNonAggregatedFieldsInGroupBy($aggregate);

        $this->assertSameSql(
            'select count(*) from ((select 1 from (select `id`, `client_id`, `name`, `amount`, (select `name` from `client` `_c_2bfe9d72a4aa` where `id` = `invoice`.`client_id`) `client` from `invoice`) `_tm` group by `client_id`, `client`)) `_tc`',
            $aggregate->action('count')->render()[0]
        );
    }

    public function testAggregateFieldExpressionSql(): void
    {
        $aggregate = $this->createInvoiceAggregate();
        $aggregate->table->getReference('client_id')->addField('order'); // @phpstan-ignore method.notFound

        $aggregate->setGroupBy([$aggregate->expr('{}', ['abc'])], [
            'xyz' => ['expr' => 'sum([amount])'],
            'sum_hasone' => ['expr' => 'sum([order])', 'type' => 'bigint'],
        ]);

        $this->assertSameSql(
            'select sum(`amount`) `xyz`, sum(`order`) `sum_hasone` from (select `id`, `client_id`, `name`, `amount`, (select `name` from `client` `_c_2bfe9d72a4aa` where `id` = `invoice`.`client_id`) `client`, (select `order` from `client` `_c_2bfe9d72a4aa` where `id` = `invoice`.`client_id`) `order` from `invoice`) `_tm` group by `abc`',
            $aggregate->action('select')->render()[0]
        );
    }
}
