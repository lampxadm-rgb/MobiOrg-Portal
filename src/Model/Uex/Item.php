<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Item extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_parent = null;
    public ?int $id_category = null;
    public ?int $id_company = null;
    public ?int $id_vehicle = null;
    public ?string $name = null;
    public ?string $section = null;
    public ?string $category = null;
    public ?string $company_name = null;
    public ?string $vehicle_name = null;
    public ?string $slug = null;
    public ?string $size = null;
    public ?string $uuid = null;
    public ?string $color = null;
    public ?string $color2 = null;
    public ?string $url_store = null;
    public ?int $quality = null;
    public ?int $is_exclusive_pledge = null;
    public ?int $is_exclusive_subscriber = null;
    public ?int $is_exclusive_concierge = null;
    public ?int $is_commodity = null;
    public ?int $is_harvestable = null;
    public ?string $screenshot = null;
    public string|array|null $attributes = null;
    public string|array|null $notification = null;
    public ?string $game_version = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    
    // Additional properties observed
    public string|int|float|null $note = null;
    public string|int|float|null $price = null;
    public string|int|float|null $points = null;
}
