<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class BackupWebController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        if (!$user || (!$user->hasRole('Super Admin') && !$user->can('organizations.manage'))) {
            abort(403, 'Unauthorized. Anda tidak memiliki izin untuk mengakses menu backup.');
        }

        return view('backup.index');
    }
}