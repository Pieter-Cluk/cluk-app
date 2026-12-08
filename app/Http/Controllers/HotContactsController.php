<?php

namespace App\Http\Controllers;

use App\Services\Website\HotContacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The hot strip on every page asks this every few seconds: is a customer waiting? */
class HotContactsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $hot = HotContacts::for($request->user());

        return response()->json($hot ? $hot + ['html' => view('partials.hot-bar', ['hot' => $hot])->render()] : ['total' => 0, 'html' => '']);
    }
}
