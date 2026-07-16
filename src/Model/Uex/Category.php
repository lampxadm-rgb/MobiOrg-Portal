<?php
declare(strict_types=1);

namespace App\Model\Uex;

class Category extends UexBaseModel
{
    public ?int $id = null;
    public ?string $type = null;
    public ?string $section = null;
    public ?string $name = null;
    public ?int $is_game_related = null;
    public ?int $is_mining = null;
    public int|string|null $date_added = null;
    public int|string|null $date_modified = null;
    
    // Altri campi interni al sistema locale
    // public ?int $allow_donation = null;
}
