<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditLogger;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * PJ-001 / PJ-002 — Project Studio.
 *
 * This is the only place in MEME OS where a human writes down a launch plan, and it is deliberately the least
 * powerful screen in the system: there is no code path here that could deploy a token, sign anything or talk to a
 * chain (AGENTS.md S-2). A project is a note with a stage; a checklist item is a note with a state.
 *
 * Readiness is DERIVED from the checklist, never stored: `done / total`. A typed-in percentage would be a claim
 * with no evidence behind it, and the whole point of the checklist is that a launch is blocked by items, not by a
 * number somebody felt good about.
 */
final class ProjectController
{
    private const STAGES = ['research', 'content', 'community', 'launch_ready'];
    private const STATES = ['todo', 'doing', 'done'];
    private const SEVERITIES = ['info', 'warn', 'bad'];

    /** `projects.list` — PJ-001. */
    public function index(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $projects = DB::table('projects as p')
            ->leftJoin('project_checklist_items as i', 'i.project_id', '=', 'p.id')
            ->groupBy('p.id', 'p.key', 'p.name', 'p.stage', 'p.owner', 'p.updated_at')
            ->orderBy('p.key')
            ->select([
                'p.key',
                'p.name',
                'p.stage',
                'p.owner',
                DB::raw('count(i.id) as items_total'),
                DB::raw("count(i.id) filter (where i.state = 'done') as items_done"),
            ])
            ->get();

        $rows = $projects->map(static function ($row): array {
            $total = (int) $row->items_total;
            $done = (int) $row->items_done;

            return [
                'project' => 'project:' . $row->key,
                'name' => (string) $row->name,
                'stage' => (string) $row->stage,
                // A project with no checklist has an UNKNOWN readiness, not 0 %: nothing has been planned yet,
                // which is a different fact from "everything is still to do".
                'readiness' => $total === 0 ? null : (string) intdiv($done * 100, $total),
                'checklist' => $total === 0 ? null : $done . '/' . $total,
                'owner' => $row->owner === null ? null : (string) $row->owner,
            ];
        })->all();

        return ResourceResponse::make(
            $registry,
            'projects.list',
            [
                'columns' => [
                    ['key' => 'project', 'label' => 'Project', 'align' => 'left'],
                    ['key' => 'name', 'label' => 'Name', 'align' => 'left'],
                    ['key' => 'stage', 'label' => 'Stage', 'align' => 'left'],
                    ['key' => 'readiness', 'label' => 'Launch readiness, %', 'align' => 'right'],
                    ['key' => 'checklist', 'label' => 'Checklist', 'align' => 'left'],
                    ['key' => 'owner', 'label' => 'Owner', 'align' => 'left'],
                ],
                'rows' => $rows,
            ],
            null,
            null,
            $rows === [] ? 'no projects yet' : 'readiness is done items / total items; a project with no checklist has no readiness',
            'real',
        );
    }

    /** PJ-001 — `POST /projects`: create. State + audit + outbox in one transaction (P-6). */
    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('strategies.edit');

        $data = $request->validate([
            'key' => ['required', 'string', 'max:96', 'regex:/^[a-z0-9][a-z0-9-]*$/', 'unique:projects,key'],
            'name' => ['required', 'string', 'max:200'],
            'stage' => ['sometimes', 'string', 'in:' . implode(',', self::STAGES)],
            'owner' => ['nullable', 'string', 'max:96'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'checklist' => ['sometimes', 'array', 'max:32'],
            'checklist.*.item_key' => ['required', 'string', 'max:96', 'regex:/^[a-z0-9][a-z0-9_-]*$/'],
            'checklist.*.title' => ['required', 'string', 'max:200'],
            'checklist.*.body' => ['nullable', 'string', 'max:1000'],
            'checklist.*.severity' => ['sometimes', 'string', 'in:info,warn,bad'],
        ]);

        $id = DB::transaction(function () use ($data, $audit): string {
            $id = (string) Str::uuid();
            DB::table('projects')->insert([
                'id' => $id,
                'key' => $data['key'],
                'name' => $data['name'],
                'stage' => $data['stage'] ?? 'research',
                'owner' => $data['owner'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ((array) ($data['checklist'] ?? []) as $position => $item) {
                DB::table('project_checklist_items')->insert([
                    'id' => (string) Str::uuid(),
                    'project_id' => $id,
                    'item_key' => $item['item_key'],
                    'title' => $item['title'],
                    'body' => $item['body'] ?? null,
                    'state' => 'todo',
                    'severity' => $item['severity'] ?? 'info',
                    'position' => $position,
                ]);
            }

            $audit->record('project.created', 'project', $id, null, [
                'key' => $data['key'],
                'stage' => $data['stage'] ?? 'research',
                'checklist_items' => count((array) ($data['checklist'] ?? [])),
            ]);

            return $id;
        });

        return response()->json(['data' => ['id' => $id, 'key' => $data['key']]], 201);
    }

    /** PJ-001 — `PATCH /projects/{project}`: edit name/stage/owner. Audited, no state is invented. */
    public function update(Request $request, string $project, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('strategies.edit');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'stage' => ['sometimes', 'string', 'in:' . implode(',', self::STAGES)],
            'owner' => ['nullable', 'string', 'max:96'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $row = DB::table('projects')->where('key', $project)->first();
        abort_if($row === null, 404, 'Unknown project');

        DB::transaction(function () use ($data, $row, $audit): void {
            DB::table('projects')->where('id', $row->id)->update($data + ['updated_at' => now()]);
            $audit->record('project.updated', 'project', (string) $row->id, [
                'stage' => (string) $row->stage,
                'owner' => $row->owner,
            ], $data);
        });

        return response()->json(['data' => ['key' => $project]]);
    }

    /** PJ-002 — `projects.launch_checklist` live. */
    public function checklist(ResourceRegistry $registry, string $project): JsonResponse
    {
        Gate::authorize('simulations.view');

        $row = DB::table('projects')->where('key', $project)->first();

        // An unknown project is NOT a 404 here: this is a reader, and a reader answers "nothing to show" instead of
        // failing. That keeps the registry contract (every declared path must answer) honest without inventing a
        // project. The mutations below still 404, because writing to a project that does not exist is an error.
        $items = ($row === null ? collect() : DB::table('project_checklist_items')
            ->where('project_id', $row->id)
            ->orderBy('position')
            ->orderBy('item_key')
            ->get())
            ->map(static fn ($item): array => [
                'title' => (string) $item->title,
                'body' => $item->body === null ? null : (string) $item->body,
                'tag' => (string) $item->state,
                'severity' => (string) $item->severity,
                'at' => $item->done_at === null
                    ? null
                    : substr((string) $item->done_at, 0, 10) . 'T' . substr((string) $item->done_at, 11, 8) . 'Z',
                'item_key' => (string) $item->item_key,
            ])
            ->all();

        return ResourceResponse::make(
            $registry,
            'projects.launch_checklist',
            ['items' => $items],
            null,
            null,
            $row === null
                ? "no project with key {$project}"
                : ($items === [] ? 'this project has no checklist yet' : 'a launch is blocked by items in state todo or doing'),
            'real',
        );
    }

    /** PJ-002 — `PATCH /projects/{project}/checklist/{item}`: every change is audited. */
    public function updateChecklistItem(Request $request, string $project, string $item, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('strategies.edit');

        $data = $request->validate([
            'state' => ['required', 'string', 'in:' . implode(',', self::STATES)],
        ]);

        $row = DB::table('projects')->where('key', $project)->first();
        abort_if($row === null, 404, 'Unknown project');
        $existing = DB::table('project_checklist_items')
            ->where('project_id', $row->id)
            ->where('item_key', $item)
            ->first();
        abort_if($existing === null, 404, 'Unknown checklist item');

        DB::transaction(function () use ($data, $existing, $audit, $project): void {
            DB::table('project_checklist_items')->where('id', $existing->id)->update([
                'state' => $data['state'],
                // `done_at` is the moment it became done; re-opening clears it, because a cleared item is not done.
                'done_at' => $data['state'] === 'done' ? ($existing->done_at ?? now()) : null,
                'updated_at' => now(),
            ]);

            $audit->record('project.checklist_item_changed', 'project_checklist_item', (string) $existing->id, [
                'state' => (string) $existing->state,
            ], [
                'state' => $data['state'],
                'project' => (string) $project,
            ]);
        });

        return response()->json(['data' => ['project' => $project, 'item' => $item, 'state' => $data['state']]]);
    }
}
