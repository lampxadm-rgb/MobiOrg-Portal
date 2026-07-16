<div class="row" id="uex-stats-content">
    <?php foreach ([
        'categories' => trans('admin_uex.categories'),
        'items' => trans('admin_uex.items'),
        'commodities' => trans('admin_uex.commodities'),
        'star_systems' => trans('admin_uex.star_systems'),
        'planets' => trans('admin_uex.planets'),
        'orbits' => trans('admin_uex.orbits'),
        'moons' => trans('admin_uex.moons'),
        'cities' => trans('admin_uex.cities'),
        'space_stations' => trans('admin_uex.space_stations'),
        'outposts' => trans('admin_uex.outposts'),
        'factions' => trans('admin_uex.factions'),
        'jurisdictions' => trans('admin_uex.jurisdictions'),
        'vehicles' => trans('admin_uex.vehicles'),
    ] as $key => $label): ?>
        <li class="list-group-item d-flex justify-content-between align-items-center">
            <?= htmlspecialchars($label) ?>
            <span class="badge bg-primary rounded-pill"><?= (int)($stats[$key] ?? 0) ?></span>
        </li>
    <?php endforeach; ?>
</div>