<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\PermissionMatrix;
use App\Http\Requests\PermissionMatrixRequest;
use App\Models\Organization;
use Illuminate\Http\Response;

class PermissionMatrixController extends Controller
{
    public function __invoke(PermissionMatrixRequest $request, Organization $organization, PermissionMatrix $matrix): Response
    {
        return response()->view('playground-permissions', $matrix->handle($organization, $request->validated()))
            ->header('Cache-Control', 'private, no-store');
    }
}
