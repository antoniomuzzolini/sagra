<?php

namespace App\Exceptions;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A read or a write of an association's records that breaks the tenant
 * isolation (ADR-003): with no association at all, or for another one. It
 * is a bug, never a user's error, so it fails closed: the request answers
 * 500 and nothing is read or written.
 *
 * @see docs/review/03-roadmap.md step 10.2
 */
final class TenantContextException extends LogicException
{
    /**
     * No association and no bypass(): "every association" is never the
     * default.
     */
    public static function missing(): self
    {
        return new self('No association in the TenantContext: a query of an association\'s records needs one, or TenantContext::bypass().');
    }

    /**
     * A record written for an association that isn't the context's.
     */
    public static function otherAssociation(Model $record, int $tenantId): self
    {
        return new self(sprintf(
            'A %s of association %d written in the context of association %d.',
            class_basename($record),
            $record->getAttribute('tenant_id'),
            $tenantId,
        ));
    }
}
