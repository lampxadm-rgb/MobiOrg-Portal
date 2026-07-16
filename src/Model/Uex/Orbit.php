<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Orbit extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_star_system = null;
    public ?int $id_faction = null;
    public ?int $id_jurisdiction = null;
    public ?string $name = null;
    public ?string $name_origin = null; // discovery name
    public ?string $code = null; // our code
    public ?int $is_available = null;      // UEX
    public ?int $is_available_live = null; // Star Citizen
    public ?int $is_visible = null;        // UEX (public)
    public ?int $is_default = null;
    public ?int $is_lagrange = null;
    public ?int $is_man_made = null;
    public ?int $is_asteroid = null;
    public ?int $is_planet = null;
    public ?int $is_star = null;
    public ?int $is_jump_point = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public ?string $star_system_name = null;
    public ?string $faction_name = null;
    public ?string $jurisdiction_name = null;
}