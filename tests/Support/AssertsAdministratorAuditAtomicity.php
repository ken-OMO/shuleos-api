<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

trait AssertsAdministratorAuditAtomicity
{
    protected function assertAdministratorAuditAtomicity(
        string $table, string $action, string $actorId, Closure $mutate, Closure $snapshot
    ): void {
        SchoolBusinessTestDatabase::assertIsolated();
        $this->assertMatchesRegularExpression('/\A[a-z_]+\z/', $table);
        $before = $snapshot();
        $actorEvents = DB::table('audit_logs')->where('user_id', $actorId);
        $eventCount = $actorEvents->count();
        $events = (clone $actorEvents)->where('action', $action);
        $this->assertSame(0, $events->count());

        // NOT VALID leaves fixtures untouched but rejects new writes to the
        // selected table. The outer test transaction rolls back the test DDL.
        foreach (['audit_logs', $table] as $blocked) {
            DB::statement("ALTER TABLE public.\"{$blocked}\" ADD CONSTRAINT auth011_reject_write CHECK (false) NOT VALID");
            try {
                $mutate();
                $this->fail("The {$blocked} rejection did not abort the operation.");
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
                $this->assertStringContainsString('auth011_reject_write', $exception->errorInfo[2]);
            } finally {
                DB::statement("ALTER TABLE public.\"{$blocked}\" DROP CONSTRAINT auth011_reject_write");
            }
            $this->assertSame($before, $snapshot());
            $this->assertSame(0, $events->count());
            $this->assertSame($eventCount, $actorEvents->count());
        }

        $mutate();
        $this->assertNotSame($before, $snapshot());
        $this->assertSame(1, $events->count());
        $this->assertSame($eventCount + 1, $actorEvents->count());
    }
}
