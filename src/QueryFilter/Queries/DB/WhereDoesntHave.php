<?php

namespace eloquentFilter\QueryFilter\Queries\DB;

use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;
use eloquentFilter\QueryFilter\Queries\BaseClause;
use eloquentFilter\QueryFilter\Queries\QueryHelper\SafeIdentifier;
use Illuminate\Database\Query\Expression as Raw;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 *
 */
class WhereDoesntHave extends BaseClause
{
    /**
     * @param $query
     * @return \Illuminate\Database\Eloquent\Builder
     *
     * @throws EloquentFilterException
     */
    public function apply($query)
    {
        if (!is_string($this->values)) {
            throw new EloquentFilterException('The doesnt_have parameter must be a relation or table name.', 1);
        }

        SafeIdentifier::assert($this->values);

        $from = $query->from;
        $tableJoin = Str::singular($this->values);
        SafeIdentifier::assert($tableJoin);
        $foreignKey = sprintf('"%s"."%s_id"', $from, $tableJoin);

        $key = $this->values . '.id';

        return $query->from($from)->whereNotExists(function ($q) use ($foreignKey, $from, $key) {
            $q->select(DB::raw(1))->from($this->values)->where($key, '=', new Raw($foreignKey));
        });
    }
}
