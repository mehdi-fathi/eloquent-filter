<?php

namespace eloquentFilter\QueryFilter\Queries\Eloquent;

use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;
use eloquentFilter\QueryFilter\Queries\BaseClause;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class WhereHas.
 */
class WhereHas extends BaseClause
{
    /**
     * @param $query
     *
     * @return Builder
     *
     * @throws EloquentFilterException
     */
    public function apply($query)
    {
        $field_row = explode('.', $this->filter);
        $field_row = end($field_row);

        $conditions = str_replace('.'.$field_row, '', $this->filter);

        RelationGuard::assertRelationPath($query->getModel(), $conditions);

        $value = $this->values;

        return $query->whereHas(
            $conditions,
            function ($q) use ($value, $field_row) {
                $condition = 'where';
                if (is_array($value)) {
                    $condition = 'whereIn';
                }
                $q->$condition($field_row, $value);
            }
        );
    }
}
