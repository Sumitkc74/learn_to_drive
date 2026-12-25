<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminHealthSnapshot;

class HealthController extends Controller
{
    public function index(AdminHealthSnapshot $health)
    {
        return view('admin.health', ['health' => $health->snapshot()]);
    }
}
