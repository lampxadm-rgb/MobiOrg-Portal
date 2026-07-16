<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Faction extends UexBaseModel
{
    public ?int $id = null;
    public ?string $ids_star_systems = null;      // csv
    public ?string $ids_factions_friendly = null; // csv
    public ?string $ids_factions_hostile = null;  // csv
    public ?string $name = null;
    public ?string $wiki = null;
    public ?int $is_piracy = null;
    public ?int $is_bounty_hunting = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
}
