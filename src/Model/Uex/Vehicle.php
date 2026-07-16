<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Vehicle extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_company = null;
    public ?int $id_parent = null;
    public ?string $ids_vehicles_loaners = null;
    public ?string $name = null;
    public ?string $name_full = null;
    public ?string $slug = null;
    public ?string $uuid = null;
    public int|float|null $scu = null;
    public ?string $crew = null;
    public int|float|null $mass = null;
    public int|float|null $width = null;
    public int|float|null $height = null;
    public int|float|null $length = null;
    public int|float|null $fuel_quantum = null;
    public int|float|null $fuel_hydrogen = null;
    public ?string $container_sizes = null;
    public int|bool|null $is_addon = null;
    public ?int $is_boarding = null;
    public ?int $is_bomber = null;
    public ?int $is_cargo = null;
    public ?int $is_carrier = null;
    public ?int $is_civilian = null;
    public ?int $is_concept = null;
    public ?int $is_construction = null;
    public ?int $is_datarunner = null;
    public ?int $is_docking = null;
    public ?int $is_emp = null;
    public ?int $is_exploration = null;
    public ?int $is_ground_vehicle = null;
    public ?int $is_hangar = null;
    public ?int $is_industrial = null;
    public ?int $is_interdiction = null;
    public ?int $is_loading_dock = null;
    public ?int $is_medical = null;
    public ?int $is_military = null;
    public ?int $is_mining = null;
    public ?int $is_passenger = null;
    public ?int $is_qed = null;
    public ?int $is_racing = null;
    public ?int $is_refinery = null;
    public ?int $is_refuel = null;
    public ?int $is_repair = null;
    public ?int $is_research = null;
    public ?int $is_salvage = null;
    public ?int $is_scanning = null;
    public ?int $is_science = null;
    public ?int $is_showdown_winner = null;
    public ?int $is_spaceship = null;
    public ?int $is_starter = null;
    public ?int $is_stealth = null;
    public ?int $is_tractor_beam = null;
    public ?int $is_quantum_capable = null;
    public ?string $url_photo = null;
    public ?string $url_store = null;
    public ?string $url_brochure = null;
    public ?string $url_hotsite = null;
    public ?string $url_video = null;
    public ?string $pad_type = null;
    public ?string $game_version = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public ?string $company_name = null;
    
    // Custom/Local fields
    public ?string $photo = null;
}
