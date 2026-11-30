<?php

namespace Marshmallow\NovaSortable;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Resources\MergeValue;
use Laravel\Nova\Contracts\ListableField;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Nova;
use ReflectionMethod;
use ReflectionNamedType;

class SortableRelationship
{
    /**
     * Resolve the relationship of the parent resource of the request.
     */
    public static function fromRequest(NovaRequest $request): Relation
    {
        $resourceClass = Nova::resourceForKey($request->viaResource);
        $model = $request->findParentModel();

        abort_if(empty($resourceClass) || empty($model), 404);

        return static::resolve($request, new $resourceClass($model), $request->viaRelationship);
    }

    /**
     * The name of the relationship comes from the request. It is only called
     * on the model when it is a relationship: a method that returns a relation,
     * or the attribute of a relationship field on the parent resource.
     */
    public static function resolve(NovaRequest $request, $parentResource, $relationship): Relation
    {
        $model = $parentResource->resource;

        abort_unless(
            is_string($relationship) && $relationship !== ''
                && (static::returnsRelation($model, $relationship) || static::isRelationshipField($request, $parentResource, $relationship)),
            403
        );

        $relation = $model->{$relationship}();

        abort_unless($relation instanceof Relation, 403);

        return $relation;
    }

    protected static function returnsRelation($model, string $method): bool
    {
        if (!method_exists($model, $method)) {
            return false;
        }

        $reflection = new ReflectionMethod($model, $method);

        if (!$reflection->isPublic() || $reflection->isStatic() || $reflection->getNumberOfRequiredParameters() > 0) {
            return false;
        }

        $type = $reflection->getReturnType();

        return $type instanceof ReflectionNamedType && is_a($type->getName(), Relation::class, true);
    }

    protected static function isRelationshipField(NovaRequest $request, $parentResource, string $relationship): bool
    {
        foreach (['fields', 'fieldsForDetail', 'fieldsForIndex'] as $method) {
            if (!method_exists($parentResource, $method)) {
                continue;
            }

            foreach (static::flattenFields($parentResource->{$method}($request)) as $field) {
                if ($field instanceof ListableField && $field->attribute === $relationship) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fields can be wrapped in panels, which are merge values.
     */
    protected static function flattenFields($fields): array
    {
        $flattened = [];

        foreach ($fields as $field) {
            if ($field instanceof MergeValue) {
                $flattened = array_merge($flattened, static::flattenFields($field->data));
            } else {
                $flattened[] = $field;
            }
        }

        return $flattened;
    }
}
