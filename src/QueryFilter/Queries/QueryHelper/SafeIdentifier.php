<?php

namespace eloquentFilter\QueryFilter\Queries\QueryHelper;

use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;

/**
 * Allows only plain SQL identifiers through request-controlled has / doesnt_have values.
 */
class SafeIdentifier
{
    /**
     * @param string $value
     *
     * @throws EloquentFilterException
     */
    public static function assert(string $value): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new EloquentFilterException('Invalid relation or column name.', 1);
        }
    }
}
