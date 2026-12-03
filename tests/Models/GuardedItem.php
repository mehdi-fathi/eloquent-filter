<?php

namespace Tests\Models;

use eloquentFilter\QueryFilter\ModelFilters\Filterable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Model used to prove relation filters cannot invoke non-relation methods.
 */
class GuardedItem extends Model
{
    use Filterable;
    use SoftDeletes;

    protected $table = 'guarded_items';

    public $timestamps = false;

    /**
     * @var array
     */
    private static $whiteListFilter = [
        'name',
    ];

    public static bool $sideEffect = false;

    public static int $macroCalls = 0;

    public function comments(): HasMany
    {
        return $this->hasMany(self::class, 'guarded_item_id');
    }

    public function notes()
    {
        return $this->hasMany(self::class, 'guarded_item_id');
    }

    public function keptComments()
    {
        return $this->hasMany(self::class, 'guarded_item_id')->where('name', 'keep');
    }

    public function filteredComments()
    {
        return $this->hasMany(self::class, 'guarded_item_id')->where(function ($query) {
            return $query->where('name', 'keep');
        });
    }

    public function wipe(): void
    {
        static::$sideEffect = true;
        $this->newQuery()->delete();
    }

    public function purge()
    {
        static::$sideEffect = true;
        $this->newQuery()->delete();

        return 'nope';
    }

    public function assignedNotes()
    {
        $relation = $this->hasMany(self::class, 'guarded_item_id')->where('name', 'keep');

        return ($relation);
    }

    public function trapped()
    {
        static::$sideEffect = true;
        $this->newQuery()->truncate();

        return $this->hasMany(self::class, 'guarded_item_id');
    }

    public function typedTrap(): HasMany
    {
        static::$sideEffect = true;
        $this->newQuery()->delete();

        return $this->hasMany(self::class, 'guarded_item_id');
    }

    public function hidden()
    {
        static::$sideEffect = true;
        $method = 'truncate';
        $this->newQuery()->$method();

        return $this->hasMany(self::class, 'guarded_item_id');
    }

    public function forwardedTrap(): HasMany
    {
        return $this->trapped();
    }
}
