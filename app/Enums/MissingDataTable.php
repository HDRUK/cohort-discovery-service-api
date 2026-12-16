<?php

namespace App\Enums;

/**
 * OMOP tables that a collection may not expose. The backing value matches the
 * concept `category` string produced by the query builder (equivalent to the
 * OMOP domain_id), so a leaf rule can be mapped straight to a missing-table
 * reason.
 */
enum MissingDataTable: string
{
    case Location = 'Location';
    case Death = 'Death';
    case Specimen = 'Specimen';

    public function reason(): string
    {
        return match ($this) {
            self::Location => 'Location data not yet available',
            self::Death => 'Death-record data not yet available',
            self::Specimen => 'Specimen data not yet available',
        };
    }

    public function flag(): string
    {
        return match ($this) {
            self::Location => 'location_enabled',
            self::Death => 'death_enabled',
            self::Specimen => 'specimen_enabled',
        };
    }

    public function minimumBunnyVersion(): string
    {
        return match ($this) {
            self::Specimen => '1.7.0',
            self::Location => '1.8.0',
            self::Death => '1.9.0',
        };
    }
}
