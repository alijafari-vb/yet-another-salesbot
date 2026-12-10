<?php

declare(strict_types=1);

namespace Faoxima\Core\Scope;

use InvalidArgumentException;

/** An explicit store scope supplied by trusted server code. Authorization is separate. */
final readonly class StoreContext
{
    public function __construct(private ScopeRef $scope)
    {
        if ($scope->kind !== ScopeRef::KIND_STORE) {
            throw new InvalidArgumentException('An exact store scope is required.');
        }
    }

    public function scope(): ScopeRef
    {
        return $this->scope;
    }

    public function equals(self $other): bool
    {
        return $this->scope->equals($other->scope);
    }
}
