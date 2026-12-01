<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OmopVocabularyConceptImpact extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'detail' => 'array',
        'collection_ids' => 'array',
    ];
}
