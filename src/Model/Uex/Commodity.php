<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Commodity extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_parent = null;
    public ?string $name = null;
    public ?string $code = null;
    public ?string $slug = null;
    public ?string $kind = null;
    public ?float $weight_scu = null;
    public ?float $price_buy = null;
    public ?float $price_sell = null;
    public ?int $is_available = null;
    public ?int $is_available_live = null;
    public ?int $is_visible = null;
    public ?int $is_extractable = null;
    public ?int $is_mineral = null;
    public ?int $is_raw = null;
    public ?int $is_pure = null;
    public ?int $is_refined = null;
    public ?int $is_refinable = null;
    public ?int $is_harvestable = null;
    public ?int $is_buyable = null;
    public ?int $is_sellable = null;
    public ?int $is_temporary = null;
    public ?int $is_illegal = null;
    public ?int $is_volatile_qt = null;
    public ?int $is_volatile_time = null;
    public ?int $is_inert = null;
    public ?int $is_explosive = null;
    public ?int $is_buggy = null;
    public ?int $is_fuel = null;
    public ?string $wiki = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public string|int|null $updated_at = null;
}
