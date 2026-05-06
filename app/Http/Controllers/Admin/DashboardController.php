<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\Run;
use App\Models\TrackerConfig;
use App\Support\Health;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function index(): View
    {
        $runs = Run::query()
            ->latest('id')
            ->with('project')
            ->paginate(15)
            ->withQueryString();

        return view('admin.dashboard', [
            'counts' => [
                'projects' => Project::count(),
                'agents'   => Agent::count(),
                'trackers' => TrackerConfig::count(),
                'drivers'  => AiDriver::count(),
            ],
            'runs'   => $runs,
            'poller' => Health::poller(),
            'queue'  => Health::queue(),
        ]);
    }
}
