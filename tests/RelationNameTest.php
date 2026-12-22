<?php

use DreamFactory\Core\Components\Builder;
use DreamFactory\Core\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Names in ?related= that are not schema relations resolve only to relation
 * methods the model declares.
 */
class RelationNameTest extends \PHPUnit\Framework\TestCase
{
    public static function names(): array
    {
        return [
            'untyped relation'     => ['owner', true],
            'typed relation'       => ['children', true],
            'typed other'          => ['summary', false],
            'void method'          => ['refreshCounts', false],
            'attribute accessor'   => ['getLabelAttribute', false],
            'needs arguments'      => ['withArgument', false],
            'static'               => ['make', false],
            'protected'            => ['hidden', false],
            'model save'           => ['save', false],
            'model touch'          => ['touch', false],
            'model delete'         => ['delete', false],
            'model push'           => ['push', false],
            'base model method'    => ['getTableSchema', false],
            'framework trait'      => ['restore', false],
            'forwarded to builder' => ['truncate', false],
            'unknown'              => ['nosuch', false],
            'empty'                => ['', false],
        ];
    }

    #[DataProvider('names')]
    public function testRelationMethods(string $name, bool $expected)
    {
        $check = new ReflectionMethod(Builder::class, 'isRelationMethod');

        $this->assertSame($expected, $check->invoke(null, new RelationNameModel(), $name));
    }
}

class RelationNameModel extends BaseModel
{
    use SoftDeletes;

    protected $table = 'relation_name';

    public function owner()
    {
        return $this->belongsTo(RelationNameModel::class, 'owner_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(RelationNameModel::class, 'owner_id');
    }

    public function summary(): array
    {
        return [];
    }

    public function refreshCounts(): void
    {
    }

    public function getLabelAttribute()
    {
        return 'label';
    }

    public function withArgument($value)
    {
        return $value;
    }

    public static function make()
    {
        return new static;
    }

    protected function hidden()
    {
        return null;
    }
}
