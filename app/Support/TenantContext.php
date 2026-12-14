<?php

namespace App\Support;

use App\Exceptions\TenantContextException;
use Closure;

/**
 * The association a request or a queued job works for (ADR-003).
 *
 * - **In a request** it is the association of the person the guard
 *   resolves: from the session (`Authenticated`) or from the remember
 *   cookie alone (`Login`). The auth middleware resolves them before the
 *   route binds its records. A guest has none; logging out clears it.
 * - **In a queued job** it is the one the job was queued in. The payload
 *   carries it, and the worker sets it again before the job unserializes
 *   its models.
 * - **Scoped:** each request and each job starts with none.
 *
 * bypass() marks a path that serves every association on purpose, like the
 * reminders and the recovery of an access. The tenant scope reads it
 * through filterId(): the module models from step 10.2, the core ones from
 * step 10.3.
 *
 * @see docs/review/03-roadmap.md steps 10.1 and 10.2
 */
final class TenantContext
{
    /** Where a queued job's payload carries the context. */
    public const PAYLOAD_KEY = 'fieste:tenant';

    private ?int $tenantId = null;

    private bool $bypassing = false;

    /**
     * The association, or null: a guest, a worker between jobs, a command.
     */
    public function id(): ?int
    {
        return $this->tenantId;
    }

    /**
     * Inside bypass(): serving every association on purpose.
     */
    public function bypassing(): bool
    {
        return $this->bypassing;
    }

    /**
     * The association a query of an association's records filters by:
     * null inside bypass(), which filters nothing. With no association it
     * fails closed: a read or a write with none is a bug, never "every
     * association".
     *
     * @throws TenantContextException
     */
    public function filterId(): ?int
    {
        if ($this->bypassing) {
            return null;
        }

        return $this->tenantId ?? throw TenantContextException::missing();
    }

    /**
     * The guard resolved a person of $tenantId.
     */
    public function enter(int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    /**
     * The person logged out: what follows is a guest's.
     */
    public function leave(): void
    {
        $this->tenantId = null;
    }

    /**
     * Runs $callback across every association. The jobs it queues run so
     * too. Whatever happens, the state before comes back.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function bypass(Closure $callback): mixed
    {
        $before = $this->bypassing;
        $this->bypassing = true;

        try {
            return $callback();
        } finally {
            $this->bypassing = $before;
        }
    }

    /**
     * What a job queued now carries.
     *
     * @return array{id: int|null, bypass: bool}
     */
    public function toPayload(): array
    {
        return ['id' => $this->tenantId, 'bypass' => $this->bypassing];
    }

    /**
     * The context a job was queued in. A job queued before payloads carried
     * it has none.
     *
     * @param  array{id?: int|null, bypass?: bool}|null  $payload
     */
    public function fromPayload(?array $payload): void
    {
        $this->tenantId = $payload['id'] ?? null;
        $this->bypassing = (bool) ($payload['bypass'] ?? false);
    }
}
