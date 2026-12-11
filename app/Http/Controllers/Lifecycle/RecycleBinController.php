<?php

namespace App\Http\Controllers\Lifecycle;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\RecycleBinRequest;
use App\Http\Resources\Lifecycle\HiddenRecordResource;
use App\Models\User;
use App\Services\Lifecycle\RecycleBin\RecycleBin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The generic recycle bin (D15, D78): what is hidden, table by table.
 * Row-level security keeps every tenant to its own rows.
 */
class RecycleBinController extends Controller
{
    /**
     * The tables the user may open that hold hidden rows, with their count.
     */
    public function index(RecycleBinRequest $request, RecycleBin $bin): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $visible = array_flip($bin->visibleTo($user));
        $entities = $bin->entities();

        $tables = [];
        foreach ($bin->summary() as $entity => $hidden) {
            if ($hidden > 0 && isset($visible[$entity])) {
                $tables[] = ['entity' => $entity, 'module' => $entities[$entity]['module'], 'hidden' => $hidden];
            }
        }

        return response()->json(['data' => $tables]);
    }

    /**
     * The hidden rows of one table, most recently hidden first.
     */
    public function show(RecycleBinRequest $request, RecycleBin $bin): AnonymousResourceCollection
    {
        return HiddenRecordResource::collection($bin->hidden(
            $request->entity(),
            $request->integer('per_page', 25),
            $request->integer('page', 1),
            $request->string('search')->trim()->toString(),
        ));
    }
}
