<?php

namespace eloquentFilter\QueryFilter\Queries\DB;

use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;
use eloquentFilter\QueryFilter\Queries\BaseClause;
use eloquentFilter\QueryFilter\Queries\QueryHelper\SafeIdentifier;
use Illuminate\Database\Query\Expression as Raw;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Class WhereHas.
 * Implements WhereHas functionality for DB queries using EXISTS clause
 */
class WhereHas extends BaseClause
{
    /**
     * Apply the WhereHas condition to the DB query
     * 
     * @param $query
     * @return \Illuminate\Database\Query\Builder
     *
     * @throws EloquentFilterException
     */
    public function apply($query)
    {
        $field_row = explode('.', $this->filter);
        $field_row = end($field_row);

        $relation = str_replace('.'.$field_row, '', $this->filter);

        foreach (explode('.', $relation) as $segment) {
            SafeIdentifier::assert($segment);
        }
        SafeIdentifier::assert($field_row);

        $relationTable = Str::plural($relation);
        SafeIdentifier::assert($relationTable);
        $relatedKey = Str::singular($relationTable);
        SafeIdentifier::assert($relatedKey);

        $value = $this->values;
        $from = $query->from;

        return $query->whereExists(function ($q) use ($relationTable, $field_row, $value, $from, $relatedKey) {
            $foreignKey = sprintf('%s.%s_id', $from, $relatedKey);
            
            $q->select(DB::raw(1))
              ->from($relationTable)
              ->whereRaw("$relationTable.id = $foreignKey");

            if (is_array($value)) {
                $q->whereIn($field_row, $value);
            } else {
                $q->where($field_row, $value);
            }
        });
    }
}
