<?php

namespace Marshmallow\NovaSortable\Http\Controllers;

use Laravel\Nova\Nova;
use Laravel\Nova\Http\Requests\NovaRequest;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Marshmallow\NovaSortable\SortableRelationship;

class SortableController
{
    public function updateOrder(NovaRequest $request)
    {
        $validationResult = $this->validateRequest($request);
        $model = $validationResult->model;

        $resourceName = $request->route('resource');
        $resourceIds = $request->input('resourceIds');
        $viaResource = $request->input('viaResource');
        $viaResourceId = $request->input('viaResourceId');
        $viaRelationship = $request->input('viaRelationship');

        // Reverse the array if it is configured to order by DESC.
        $resourceClass = $request->resource();
        if ($resourceClass::getOrderByDirection($validationResult->sortable) === 'DESC') {
            $resourceIds = array_reverse($resourceIds);
        }

        // Relationship sorting
        if (!empty($viaResource)) {
            $resourceClass = Nova::resourceForKey($viaResource);
            if (empty($resourceClass)) return response()->json(['resourceName' => 'invalid'], 400);

            $modelClass = $resourceClass::$model;
            $model = $modelClass::findOrFail($viaResourceId);

            // The relationship name comes from the request, so it is checked
            // against the parent resource before it is called on the model.
            $parentResource = new $resourceClass($model);
            $parentResource->authorizeToView($request);
            $relationship = SortableRelationship::resolve($request, $parentResource, $viaRelationship);
            $isManyToMany = $relationship instanceof BelongsToMany;

            $relatedModels = $model->{$viaRelationship}()->findMany($resourceIds);
            if ($relatedModels->count() !== sizeof($resourceIds)) return response()->json(['resourceIds' => 'invalid'], 400);

            // Sorting a many to many relationship changes the pivot rows of the
            // parent. Sorting any other relationship changes the related models.
            if ($isManyToMany) {
                $parentResource->authorizeToUpdate($request);
            } else {
                foreach ($relatedModels as $relatedModel) {
                    $request->newResourceWith($relatedModel)->authorizeToUpdate($request);
                }
            }

            // BelongsToMany
            if ($isManyToMany) {
                $relatedModels = $relatedModels->pluck(
                    $model->{$viaRelationship}()->getPivotAccessor()
                );
            }

            $relatedModel = $relatedModels->first();

            if (!empty($relatedModel)) {
                $orderColumnName = $relatedModel->determineOrderColumnName();
                $relatedKeyName = $isManyToMany
                    ? $model->{$viaRelationship}()->getRelatedPivotKeyName()
                    : $relatedModel->getKeyName();

                // Sort orderColumn values
                $sortedOrder = $relatedModels->pluck($orderColumnName)->sort()->values();
                $sortedOrder = $this->fixSortOrder($sortedOrder);

                // Validate if can be sorted
                if (method_exists($resourceClass, 'canSort')) {
                    $relatedModelsCopy = $relatedModels->values();

                    foreach ($resourceIds as $i => $id) {
                        $_model = $relatedModelsCopy->firstWhere($relatedKeyName, $id);
                        $relatedModelsCopy = $relatedModelsCopy->forget($relatedModelsCopy->search($_model));
                        $sortOrderNr = $sortedOrder[$i];

                        $canSort = $resourceClass::canSort($request, $_model);
                        if (!$canSort) {
                            $currentOrderNr = $_model->{$orderColumnName};

                            // canSort was false - check if the position changed
                            if ($currentOrderNr !== $sortedOrder[$i]) {
                                // Order changed - show error
                                return response()->json(['canNotReorder' => $id], 400);
                            }
                        }
                    }
                }

                $relatedModelsCopy = $relatedModels->values();
                foreach ($resourceIds as $i => $id) {
                    $_model = $relatedModelsCopy->firstWhere($relatedKeyName, $id);
                    $relatedModelsCopy = $relatedModelsCopy->forget($relatedModelsCopy->search($_model));
                    $sortOrderNr = $sortedOrder[$i];

                    $_model->{$orderColumnName} = $sortOrderNr;
                    $_model->save();
                }
            }

            return response('', 204);
        }

        // Regular ordering
        $resourceClass = Nova::resourceForKey($resourceName);
        if (empty($resourceClass)) return response()->json(['resourceName' => 'invalid'], 400);

        $modelClass = $resourceClass::$model;
        $query = $modelClass::query();
        if (method_exists($modelClass, 'trashed')) {
            $models = $resourceClass::indexQuery($request, $query)->withTrashed()->findMany($resourceIds);
        } else {
            $models = $resourceClass::indexQuery($request, $query)->findMany($resourceIds);
        }
        if ($models->count() !== sizeof($resourceIds)) return response()->json(['resourceIds' => 'invalid'], 400);

        foreach ($models as $model) {
            (new $resourceClass($model))->authorizeToUpdate($request);
        }

        $model = $models->first();
        $modelKeyName = $model->getKeyName();
        $orderColumnName = $model->determineOrderColumnName();

        // Sort orderColumn values
        $sortedOrder = $models->pluck($orderColumnName)->sort()->values();
        $sortedOrder = $this->fixSortOrder($sortedOrder);

        // Validate if can be sorted
        if (method_exists($resourceClass, 'canSort')) {
            foreach ($resourceIds as $i => $id) {
                $_model = $models->firstWhere($modelKeyName, $id);
                $canSort = $resourceClass::canSort($request, $_model);
                if (!$canSort) {
                    // canSort was false - check if the position changed
                    if ($_model->{$orderColumnName} !== $sortedOrder[$i]) {
                        // Order changed - show error
                        return response()->json(['canNotReorder' => $id], 400);
                    }
                }
            }
        }

        // Continue with reorder
        foreach ($resourceIds as $i => $id) {
            $_model = $models->firstWhere($modelKeyName, $id);
            $_model->{$orderColumnName} = $sortedOrder[$i];
            $_model->save();
        }

        return response('', 204);
    }

    public function moveToStart(NovaRequest $request)
    {
        $validationResult = $this->validateRequest($request);
        $this->authorizeMove($request);
        $resourceClass = $request->resource();
        $sort_desc = $resourceClass::getOrderByDirection($validationResult->sortable) == 'DESC';
        $method = $sort_desc ? 'moveToEnd' : 'moveToStart';
        $validationResult->model->{$method}();
        return response('', 204);
    }

    public function moveToEnd(NovaRequest $request)
    {
        $validationResult = $this->validateRequest($request);
        $this->authorizeMove($request);
        $resourceClass = $request->resource();
        $sort_desc = $resourceClass::getOrderByDirection($validationResult->sortable) == 'DESC';
        $method = $sort_desc ? 'moveToStart' : 'moveToEnd';
        $validationResult->model->{$method}();
        return response('', 204);
    }

    protected function validateRequest(NovaRequest $request)
    {
        $request->validate([
            'resourceId' => 'present',
            'resourceIds' => 'required_if:resourceId,null',
            'relatedResource' => 'present',
            'relationshipType' => 'present',
            'viaRelationship' => 'present',
            'viaResource' => 'present',
            'viaResourceId' => 'present',
        ]);

        // The relationship name comes from the request. Check it before
        // anything calls it on the parent model.
        if (!empty($request->input('viaResource'))) {
            SortableRelationship::fromRequest($request);
        }

        $resourceClass = $request->resource();
        return $resourceClass::getSortability($request);
    }

    /**
     * Moving a row in a many to many relationship changes a pivot row of the
     * parent. Moving any other row changes the resource itself.
     */
    protected function authorizeMove(NovaRequest $request)
    {
        if ($request->viaManyToMany()) {
            $resourceClass = Nova::resourceForKey($request->viaResource);
            $model = $request->findParentModel();

            abort_if(empty($resourceClass) || empty($model), 404);

            (new $resourceClass($model))->authorizeToUpdate($request);

            return;
        }

        $request->findResourceOrFail()->authorizeToUpdate($request);
    }

    protected function fixSortOrder($sortOrder)
    {
        $improvedSortedOrder = [];
        $previousSortOrderNr = null;
        foreach ($sortOrder as $i => $orderNr) {
            $sortOrderNr = $orderNr ?? ((int) $previousSortOrderNr) + 1;
            if ($sortOrderNr === $previousSortOrderNr) $sortOrderNr += 1;
            $previousSortOrderNr = $sortOrderNr;
            $improvedSortedOrder[$i] = $sortOrderNr;
        }
        return $improvedSortedOrder;
    }
}
