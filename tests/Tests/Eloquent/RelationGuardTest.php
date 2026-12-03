<?php

namespace Tests\Tests\Eloquent;

use eloquentFilter\QueryFilter\Exceptions\EloquentFilterException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use Tests\Models\GuardedItem;

class RelationGuardTest extends \TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->request->shouldReceive('query')->byDefault()->andReturn([]);

        Schema::dropIfExists('guarded_items');
        Schema::create('guarded_items', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->unsignedInteger('guarded_item_id')->nullable();
            $table->softDeletes();
        });

        DB::table('guarded_items')->insert(['name' => 'keep']);
        GuardedItem::$sideEffect = false;
        GuardedItem::$macroCalls = 0;
        GuardedItem::setWhiteListFilter(['name']);
    }

    public function tearDown(): void
    {
        $this->forgetRelationMacros();
        Schema::dropIfExists('guarded_items');

        parent::tearDown();
    }

    public function testDoesntHaveStillFiltersARealRelation(): void
    {
        $actual = GuardedItem::filter([
            'doesnt_have' => 'comments',
        ]);

        $nested = GuardedItem::filter([
            'doesnt_have' => 'notes.comments',
        ]);

        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->doesntHave('comments')->toSql()),
            $this->normalizeAliases($actual->toSql())
        );
        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->doesntHave('notes.comments')->toSql()),
            $this->normalizeAliases($nested->toSql())
        );
        $this->assertSame(1, DB::table('guarded_items')->count());
    }

    public function testDoesntHaveAcceptsARelationMacro(): void
    {
        GuardedItem::resolveRelationUsing('macroNotes', function ($model) {
            return $model->hasMany(GuardedItem::class, 'guarded_item_id');
        });

        $actual = GuardedItem::filter([
            'doesnt_have' => 'macroNotes',
        ]);

        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->doesntHave('macroNotes')->toSql()),
            $this->normalizeAliases($actual->toSql())
        );
    }

    public function testDoesntHaveTruncateDoesNotEmptyTheTable(): void
    {
        $this->assertRejectedWithoutWriting('truncate');
        $this->assertRejectedWithoutWriting('TRUNCATE');
        $this->assertRejectedWithoutWriting('comments.truncate');
    }

    public function testDoesntHaveDoesNotCallFrameworkOrLocalMutators(): void
    {
        $this->assertRejectedWithoutWriting('delete');
        $this->assertRejectedWithoutWriting('forceDelete');
        $this->assertRejectedWithoutWriting('restore');
        $this->assertRejectedWithoutWriting('save');
        $this->assertRejectedWithoutWriting('pushQuietly');
        $this->assertRejectedWithoutWriting('touchOwners');
        $this->assertRejectedWithoutWriting('wipe');
        $this->assertRejectedWithoutWriting('purge');
        $this->assertRejectedWithoutWriting('trapped');
        $this->assertRejectedWithoutWriting('typedTrap');
        $this->assertRejectedWithoutWriting('hidden');
        $this->assertRejectedWithoutWriting('forwardedTrap');
        $this->assertFalse(GuardedItem::$sideEffect);
        $this->assertSame(1, DB::table('guarded_items')->whereNull('deleted_at')->count());
    }

    public function testDoesntHaveRejectsNonRelationInput(): void
    {
        $this->assertRejectedWithoutWriting('comments;drop');
        $this->assertRejectedWithoutWriting('name');
    }

    public function testDoesntHaveRejectsNonStringShapes(): void
    {
        $this->assertRejectedWithoutWriting(['truncate']);
        $this->assertRejectedWithoutWriting(['like' => 'truncate']);
        $this->assertRejectedWithoutWriting(['start' => '2020-01-01', 'end' => '2020-01-02']);
        $this->assertRejectedWithoutWriting(['operator' => '>', 'value' => 1]);
        $this->assertRejectedWithoutWriting(['fuzzy' => 'truncate']);
    }

    public function testWhereHasRejectsNonRelationEvenWhenWhitelistAllowsEveryField(): void
    {
        GuardedItem::setWhiteListFilter(['*']);

        $attacks = [
            ['truncate.id' => 1],
            ['delete' => ['id' => 1]],
            ['save' => ['id' => 1]],
            ['restore' => ['id' => 1]],
            ['wipe' => ['id' => 1]],
            ['trapped' => ['id' => 1]],
            ['typedTrap' => ['id' => 1]],
            ['hidden' => ['id' => 1]],
            ['forwardedTrap' => ['id' => 1]],
            ['comments' => ['truncate' => ['id' => 1]]],
        ];

        foreach ($attacks as $request) {
            try {
                GuardedItem::filter($request);
                $this->fail('Non-relation was accepted: '.json_encode($request));
            } catch (EloquentFilterException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }

            $this->assertSame(1, DB::table('guarded_items')->whereNull('deleted_at')->count(), json_encode($request).' changed the table');
        }

        $this->assertFalse(GuardedItem::$sideEffect);
    }

    public function testWhereHasStillConstrainsRealRelations(): void
    {
        GuardedItem::setWhiteListFilter(['*']);

        $typed = GuardedItem::filter([
            'comments' => ['id' => 5],
        ]);
        $untyped = GuardedItem::filter([
            'notes' => ['comments' => ['id' => 5]],
        ]);

        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->whereHas('comments', function ($query) {
                $query->where('id', 5);
            })->toSql()),
            $this->normalizeAliases($typed->toSql())
        );
        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->whereHas('notes.comments', function ($query) {
                $query->where('id', 5);
            })->toSql()),
            $this->normalizeAliases($untyped->toSql())
        );
        $this->assertSame([5], $typed->getBindings());
        $this->assertSame([5], $untyped->getBindings());
    }

    public function testDoesntHaveKeepsConstraintsOnTheRelation(): void
    {
        $actual = GuardedItem::filter([
            'doesnt_have' => 'keptComments',
        ]);

        $expected = GuardedItem::query()->doesntHave('keptComments');

        $this->assertSame($this->normalizeAliases($expected->toSql()), $this->normalizeAliases($actual->toSql()));
        $this->assertSame($expected->getBindings(), $actual->getBindings());
        $this->assertSame(1, DB::table('guarded_items')->whereNull('deleted_at')->count());
    }

    public function testDoesntHaveAllowsAConstraintClosureInsideTheRelation(): void
    {
        $actual = GuardedItem::filter([
            'doesnt_have' => 'filteredComments',
        ]);
        $expected = GuardedItem::query()->doesntHave('filteredComments');

        $this->assertSame($this->normalizeAliases($expected->toSql()), $this->normalizeAliases($actual->toSql()));
        $this->assertSame($expected->getBindings(), $actual->getBindings());
    }

    public function testDoesntHaveAcceptsARelationStoredInAVariable(): void
    {
        $actual = GuardedItem::filter([
            'doesnt_have' => 'assignedNotes',
        ]);
        $nested = GuardedItem::filter([
            'doesnt_have' => 'assignedNotes.comments',
        ]);
        $expected = GuardedItem::query()->doesntHave('assignedNotes');
        $expectedNested = GuardedItem::query()->doesntHave('assignedNotes.comments');

        $this->assertSame($this->normalizeAliases($expected->toSql()), $this->normalizeAliases($actual->toSql()));
        $this->assertSame($expected->getBindings(), $actual->getBindings());
        $this->assertSame($this->normalizeAliases($expectedNested->toSql()), $this->normalizeAliases($nested->toSql()));
        $this->assertSame(1, DB::table('guarded_items')->whereNull('deleted_at')->count());
    }

    public function testRelationMacroIsReadWithoutBeingCalled(): void
    {
        GuardedItem::resolveRelationUsing('macroNotes', function ($model) {
            GuardedItem::$macroCalls++;

            return $model->hasMany(GuardedItem::class, 'guarded_item_id');
        });
        GuardedItem::resolveRelationUsing(
            'arrowNotes',
            fn ($model) => $model->hasMany(GuardedItem::class, 'guarded_item_id')
        );

        $actual = GuardedItem::filter([
            'doesnt_have' => 'macroNotes.comments',
        ]);
        $this->assertSame(1, GuardedItem::$macroCalls);

        $arrow = GuardedItem::filter([
            'doesnt_have' => 'arrowNotes',
        ]);

        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->doesntHave('macroNotes.comments')->toSql()),
            $this->normalizeAliases($actual->toSql())
        );
        $this->assertSame(
            $this->normalizeAliases(GuardedItem::query()->doesntHave('arrowNotes')->toSql()),
            $this->normalizeAliases($arrow->toSql())
        );
    }

    public function testRelationMacroThatMutatesIsRejectedBeforeItRuns(): void
    {
        GuardedItem::resolveRelationUsing('macroWipe', function ($model) {
            GuardedItem::$sideEffect = true;
            $model->newQuery()->truncate();

            return $model->hasMany(GuardedItem::class, 'guarded_item_id');
        });

        $this->assertRejectedWithoutWriting('macroWipe');
        $this->assertFalse(GuardedItem::$sideEffect);
        $this->assertSame(0, GuardedItem::$macroCalls);
    }

    public function testRealMethodWinsOverARelationMacroOfTheSameName(): void
    {
        GuardedItem::resolveRelationUsing('purge', function ($model) {
            return $model->hasMany(GuardedItem::class, 'guarded_item_id');
        });

        $this->assertRejectedWithoutWriting('purge');
        $this->assertFalse(GuardedItem::$sideEffect);
    }

    /**
     * @param mixed $relation
     */
    private function assertRejectedWithoutWriting($relation): void
    {
        try {
            GuardedItem::filter([
                'doesnt_have' => $relation,
            ]);
            $this->fail('Relation value was accepted: '.json_encode($relation));
        } catch (EloquentFilterException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('guarded_items')->whereNull('deleted_at')->count());
    }

    private function normalizeAliases(string $sql): string
    {
        return preg_replace('/laravel_reserved_\d+/', 'laravel_reserved_n', $sql);
    }

    private function forgetRelationMacros(): void
    {
        $property = new ReflectionProperty(GuardedItem::class, 'relationResolvers');
        $property->setAccessible(true);
        $map = $property->getValue();
        unset($map[GuardedItem::class]);

        if (PHP_VERSION_ID >= 80300) {
            $property->setValue($map);

            return;
        }

        $property->setValue(null, $map);
    }
}
