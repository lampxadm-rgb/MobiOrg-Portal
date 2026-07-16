<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Moon extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_star_system = null;
    public ?int $id_planet = null;
    public ?int $id_orbit = null;
    public ?int $id_faction = null;
    public ?int $id_jurisdiction = null;
    public ?string $name = null;
    public ?string $name_origin = null; // first moon names
    public ?string $code = null;        // our code
    public ?int $is_available = null;      // UEX
    public ?int $is_available_live = null; // Star Citizen
    public ?int $is_visible = null;        // UEX (public)
    public ?int $is_default = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public ?string $star_system_name = null;
    public ?string $planet_name = null;
    public ?string $orbit_name = null;
    public ?string $faction_name = null;
    public ?string $jurisdiction_name = null;
}
