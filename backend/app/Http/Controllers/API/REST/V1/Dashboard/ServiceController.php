<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Services\System\ServiceManager;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class ServiceController
{
    public function __construct(protected ServiceManager $services)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(): Response
    {
        return APIResponse::ok($this->services->list());
    }

    /**
     * start / stop / restart / reload one unit.
     */
    public function control(string $unit, string $action): Response
    {
        if (! in_array($action, ServiceManager::ACTIONS, true)) {
            return APIResponse::notFound('Unknown action');
        }
        return APIResponse::ok($this->services->control($unit, $action));
    }
}
