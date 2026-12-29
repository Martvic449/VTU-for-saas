<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TenantTransactionController
{
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless($tenant, 404);
        $membership = DB::table('tenant_user')->where('tenant_id', $tenant->id)->where('user_id', $request->user()->id)->where('status', 'active')->first();
        abort_unless($membership, 403);
        $columns = ['reference', 'status', 'sell_minor', 'currency', 'created_at', 'completed_at'];
        if (($membership->role ?? null) === 'tenant-owner') $columns[] = 'cost_minor';
        $records = DB::table('transactions')->where('tenant_id', $tenant->id)
            ->select($columns)->latest()->paginate(25);
        return response()->json(['data' => $records]);
    }
}
