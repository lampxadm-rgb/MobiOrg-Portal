<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;

/**
 * Home Controller — Dashboard placeholder.
 */
class HomeController extends Controller
{
    /**
     * GET / — Home/Dashboard page.
     */
    public function index(): void
    {
        $this->render('home', [
            'pageTitle' => trans('app.name'),
        ]);
    }
}