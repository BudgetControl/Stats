<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Test;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

abstract class InMemoryDatabaseTestCase extends TestCase
{
    protected DB $db;
    private array $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = [
            'capsule' => (new ReflectionProperty(DB::class, 'instance'))->getValue(),
            'resolver' => Model::getConnectionResolver(),
            'dispatcher' => Model::getEventDispatcher(),
            'clock' => Carbon::getTestNow(),
            'key' => $_ENV['APP_KEY'] ?? null,
        ];
        $_ENV['APP_KEY'] = 'weekly-balance-test';
        $this->db = new DB();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        Model::unsetEventDispatcher();
        $this->db->bootEloquent();
    }

    protected function tearDown(): void
    {
        try {
            $this->db->getConnection()->disconnect();
        } finally {
            (new ReflectionProperty(DB::class, 'instance'))->setValue(null, $this->previous['capsule']);
            if ($this->previous['resolver'] === null) Model::unsetConnectionResolver();
            else Model::setConnectionResolver($this->previous['resolver']);
            if ($this->previous['dispatcher'] === null) Model::unsetEventDispatcher();
            else Model::setEventDispatcher($this->previous['dispatcher']);
            Carbon::setTestNow($this->previous['clock']);
            if ($this->previous['key'] === null) unset($_ENV['APP_KEY']);
            else $_ENV['APP_KEY'] = $this->previous['key'];
            parent::tearDown();
        }
    }
}
