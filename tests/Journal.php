<?php

namespace CorpWalletManager\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * SeAT's corporation_wallet_journals in an in-memory database, reached the way
 * the plugin reaches it in SeAT: through the DB, Schema and Cache facades. The
 * cache keeps nothing, so every call reads the journal.
 */
final class Journal
{
    /** @var array<int, array<string, mixed>> every row stored, in the order SeAT stored it */
    public array $rows = [];

    private Capsule $capsule;

    public function __construct()
    {
        $this->capsule = new Capsule();
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $app = new Container();
        Container::setInstance($app);
        $app->instance('db', $this->capsule->getDatabaseManager());
        $app->singleton('db.schema', fn () => $this->capsule->getConnection()->getSchemaBuilder());
        $app->instance('cache', new class {
            public function remember(string $key, mixed $ttl, callable $callback): mixed
            {
                return $callback();
            }
        });

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        // MySQL's own, which SQLite lacks. Only the month is ever asked for.
        $this->capsule->getConnection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn (string $date, string $format): string => $format === '%Y-%m' ? substr($date, 0, 7) : throw new \LogicException($format),
            2
        );

        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('corporation_wallet_journals', function ($table) {
            $table->bigIncrements('internal_id');
            $table->bigInteger('corporation_id')->index();
            $table->integer('division');
            $table->bigInteger('id')->index();
            $table->dateTime('date')->index();
            $table->string('ref_type');
            $table->bigInteger('first_party_id')->nullable();
            $table->bigInteger('second_party_id')->nullable();
            $table->double('amount')->nullable();
            $table->bigInteger('context_id')->nullable();
            $table->string('context_id_type')->nullable();
            $table->string('description');
        });
        $schema->create('character_infos', function ($table) {
            $table->bigInteger('character_id')->primary();
            $table->string('name');
        });
        $schema->create('corporation_infos', function ($table) {
            $table->bigInteger('corporation_id')->primary();
            $table->string('name');
        });
        $schema->create('corpwalletmanager_settings', function ($table) {
            $table->increments('id');
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    /** The contributions table, as the plugin's own migrations make it. */
    public function contributions(): void
    {
        foreach (glob(dirname(__DIR__) . '/src/database/migrations/*_contributions.php') as $file) {
            require_once $file;
            $class = implode('', array_map('ucfirst', explode('_', substr(basename($file, '.php'), 18))));
            (new $class())->up();
        }
    }

    /** Store a row the way SeAT does: whatever its date, it takes the next internal_id. */
    public function store(array $row): int
    {
        $internalId = count($this->rows) + 1;
        $row += [
            'internal_id'     => $internalId,
            'corporation_id'  => 98000001,
            'division'        => 1,
            'id'              => 20000000000 + $internalId,
            'ref_type'        => 'bounty_prizes',
            'first_party_id'  => 1000125,
            'second_party_id' => null,
            'amount'          => 1.0,
            'context_id'      => null,
            'context_id_type' => null,
            'description'     => 'Row ' . $internalId,
        ];
        $this->capsule->getConnection()->table('corporation_wallet_journals')->insert($row);
        $this->rows[] = $row;

        return $internalId;
    }

    public function name(int $characterId, string $name): void
    {
        $this->capsule->getConnection()->table('character_infos')->insert(['character_id' => $characterId, 'name' => $name]);
    }

    /**
     * The reads $call makes of the journal, as SQL and bindings.
     *
     * @return array<int, array{query: string, bindings: array<int, mixed>}>
     */
    public function readsOf(callable $call): array
    {
        $connection = $this->capsule->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $call();
        $connection->disableQueryLog();

        return array_values(array_filter(
            $connection->getQueryLog(),
            fn (array $read) => str_contains($read['query'], 'from "corporation_wallet_journals"')
        ));
    }

    public function close(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        Model::unsetConnectionResolver();
    }
}
