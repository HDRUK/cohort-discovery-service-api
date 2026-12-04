<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OmopVocabularyConceptChange extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'changes' => 'array',
    ];
}
