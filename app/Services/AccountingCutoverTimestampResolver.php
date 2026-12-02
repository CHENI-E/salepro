<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class AccountingCutoverTimestampResolver
{
    public function resolve(Model $model): ?Carbon
    {
        if (!$model->created_at) {
            return null;
        }

        $createdAt = Carbon::parse($model->created_at);
        if (!$createdAt->isStartOfDay() || !$model->updated_at) {
            return $createdAt;
        }

        $persistedAt = Carbon::parse($model->updated_at);
        if ($persistedAt->isSameDay($createdAt) && $persistedAt->gt($createdAt)) {
            return $persistedAt;
        }

        return $createdAt;
    }
}
