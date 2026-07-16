<?php
declare(strict_types=1);

namespace App\Model\Uex;

class SpaceStation extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_star_system = null;
    public ?int $id_planet = null;
    public ?int $id_orbit = null;
    public ?int $id_moon = null;
    public ?int $id_city = null;
    public ?int $id_faction = null;
    public ?int $id_jurisdiction = null;
    public ?string $name = null;
    public ?string $nickname = null;
    public ?int $is_available = null;
    public ?int $is_available_live = null;
    public ?int $is_visible = null;
    public ?int $is_default = null;
    public ?int $is_monitored = null;
    public ?int $is_armistice = null;
    public ?int $is_landable = null;
    public ?int $is_decommissioned = null;
    public ?int $is_lagrange = null;
    public ?int $is_jump_point = null;
    public ?int $has_quantum_marker = null;
    public ?int $has_trade_terminal = null;
    public ?int $has_habitation = null;
    public ?int $has_refinery = null;
    public ?int $has_cargo_center = null;
    public ?int $has_clinic = null;
    public ?int $has_food = null;
    public ?int $has_shops = null;
    public ?int $has_refuel = null;
    public ?int $has_repair = null;
    public ?int $has_gravity = null;
    public ?int $has_loading_dock = null;
    public ?int $has_docking_port = null;
    public ?int $has_freight_elevator = null;
    public ?string $pad_types = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public ?string $star_system_name = null;
    public ?string $planet_name = null;
    public ?string $orbit_name = null;
    public ?string $city_name = null;
    public ?string $faction_name = null;
    public ?string $jurisdiction_name = null;
}
