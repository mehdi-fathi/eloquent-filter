<?php

namespace eloquentFilter\QueryFilter\Queries\Eloquent;

use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;
use eloquentFilter\QueryFilter\Queries\BaseClause;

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
            throw new EloquentFilterException('The doesnt_have parameter must be a relation name.', 1);
        }

        RelationGuard::assertRelationPath($query->getModel(), $this->values);

        return $query->doesntHave($this->values);
    }
}
