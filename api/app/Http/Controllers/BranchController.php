<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class BranchController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'branches' => DB::table('branches')->orderBy('code')->get(['id', 'name', 'code', 'status']),
        ]);
    }
}
