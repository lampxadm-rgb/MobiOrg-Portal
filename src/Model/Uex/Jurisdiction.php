<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Jurisdiction extends UexBaseModel
{
    public ?int $id = null;
    public ?string $id_faction = null; // csv
    public ?string $name = null;
    public ?string $nickname = null;
    public ?int $is_available = null;      // UEX
    public ?int $is_available_live = null; // Star Citizen
    public ?int $is_visible = null;        // UEX (public)
    public ?int $is_default = null;
    public ?string $wiki = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    public ?string $faction_name = null;
}
