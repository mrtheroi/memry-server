<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\OAuth\OAuthConnections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class OAuthConnectionsController extends Controller
{
    public function __construct(private readonly OAuthConnections $connections) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->connections->of($request->user()->id)]);
    }

    public function destroy(Request $request, string $id): Response
    {
        abort_unless(Str::isUuid($id) && $this->connections->disconnect($request->user()->id, $id), 404);

        return response()->noContent();
    }
}
