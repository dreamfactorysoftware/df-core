<?php

namespace DreamFactory\Core\Components;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Models\BaseModel;
use DreamFactory\Core\Database\Schema\RelationSchema;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;

class Builder extends EloquentBuilder
{
    /**
     * Get the relation instance for the given relation name.
     *
     * @param  string $relation
     *
     * @return Relation
     * @throws BadRequestException
     */
    public function getRelation($relation)
    {
        $query = Relation::noConstraints(
            function () use ($relation){
                /** @var BaseModel $model */
                $model = $this->getModel();
                $relationType = $model->getReferencingType($relation);

                if (RelationSchema::HAS_ONE === $relationType) {
                    return $model->getHasOneByRelationName($relation);
                } elseif (RelationSchema::HAS_MANY === $relationType) {
                    return $model->getHasManyByRelationName($relation);
                } elseif (RelationSchema::MANY_MANY === $relationType) {
                    return $model->getBelongsToManyByRelationName($relation);
                } elseif (RelationSchema::BELONGS_TO === $relationType) {
                    return $model->getBelongsToByRelationName($relation);
                }

                return null;
            }
        );

        if (!empty($query)) {
            return $query;
        }

        if (!static::isRelationMethod($this->getModel(), $relation)) {
            throw new BadRequestException('Unknown relationship: ' . $relation);
        }

        $result = parent::getRelation($relation);
        if (!$result instanceof Relation) {
            throw new BadRequestException('Unknown relationship: ' . $relation);
        }

        return $result;
    }

    /**
     * Whether the model declares a method of this name that can define a relation:
     * public, not static, without required parameters, declared by the model class
     * itself rather than inherited from the base model classes or the framework's
     * model traits (such as save(), touch() or restore()), not an attribute
     * accessor (getFooAttribute()), and without a declared return type other
     * than a relation.
     *
     * @param object $model
     * @param string $name
     *
     * @return bool
     */
    protected static function isRelationMethod($model, $name)
    {
        if (!is_string($name) || ('' === $name) || !method_exists($model, $name) ||
            method_exists(BaseModel::class, $name) || preg_match('/^get.+Attribute$/', $name)
        ) {
            return false;
        }

        $method = new \ReflectionMethod($model, $name);
        if (!$method->isPublic() || $method->isStatic() || ($method->getNumberOfRequiredParameters() > 0)) {
            return false;
        }
        // nor one of the framework's model traits, e.g. restore() of SoftDeletes
        foreach (class_uses_recursive($model) as $trait) {
            if ((0 === strpos($trait, 'Illuminate\\')) && method_exists($trait, $name)) {
                return false;
            }
        }

        $type = $method->getReturnType();
        if (null === $type) {
            return true;
        }

        return ($type instanceof \ReflectionNamedType) && !$type->isBuiltin() &&
            is_a($type->getName(), Relation::class, true);
    }
}