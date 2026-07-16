<?php
declare(strict_types=1);

namespace App\Model\Uex;

class StarSystem extends UexBaseModel
{
    public ?int $id = null;
    public ?int $id_faction = null;
    public ?int $id_jurisdiction = null;
    public ?string $name = null;
    public ?string $code = null; // our code
    public ?int $is_available = null;      // UEX
    public ?int $is_available_live = null; // Star Citizen
    public ?int $is_visible = null;        // UEX (public)
    public ?int $is_default = null;
    public ?string $wiki = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public ?string $faction_name = null;
    public ?string $jurisdiction_name = null;
}
