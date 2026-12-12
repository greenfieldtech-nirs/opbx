<?php

declare(strict_types=1);

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A HasOne that also requires the related row to belong to the parent's organization,
 * lazily and when eager loading, even when OrganizationScope is bypassed. A null key
 * never matches (eager loading drops null keys; match() re-checks).
 */
class SameOrganizationHasOne extends HasOne
{
    public function addConstraints(): void
    {
        parent::addConstraints();

        if (static::$constraints) {
            $this->query->where($this->related->qualifyColumn('organization_id'), $this->parent->organization_id);
        }
    }

    public function match(array $models, Collection $results, $relation): array
    {
        foreach ($models as $model) {
            $token = $model->getAttribute($this->localKey);
            $model->setRelation($relation, $token === null ? null : $results->first(
                fn ($row) => $row->getAttribute($this->getForeignKeyName()) === $token
                    && $row->organization_id === $model->organization_id
            ));
        }

        return $models;
    }
}
