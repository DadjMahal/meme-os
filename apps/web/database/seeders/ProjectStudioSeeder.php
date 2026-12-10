<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PJ-001 / PJ-002 — two projects for the local demo, with checklists a person can actually work through.
 *
 * The data is deliberately mundane: one project early in research, one almost ready. Their readiness numbers come
 * out of the items below (done / total) rather than being typed in, which is the whole point of the screen — and
 * the demo can therefore never show a readiness the checklist does not support.
 */
final class ProjectStudioSeeder extends Seeder
{
    public function run(): void
    {
        $projects = [
            [
                'key' => 'moon-cat',
                'name' => 'Moon Cat',
                'stage' => 'content',
                'owner' => 'demo',
                'notes' => 'Community-first relaunch of a retired mascot. Nothing here deploys a token.',
                'checklist' => [
                    ['narrative', 'Narrative & brand', 'draft ready', 'done', 'info'],
                    ['tokenomics', 'Tokenomics reviewed', null, 'doing', 'warn'],
                    ['legal', 'Legal review', 'required before any public launch', 'todo', 'bad'],
                    ['content', 'Content calendar', '14 posts drafted', 'done', 'info'],
                ],
            ],
            [
                'key' => 'silver-frog',
                'name' => 'Silver Frog',
                'stage' => 'research',
                'owner' => 'demo',
                'notes' => 'Art-first experiment. Two of four checks are still open.',
                'checklist' => [
                    ['narrative', 'Narrative & brand', 'one-line pitch agreed', 'done', 'info'],
                    ['tokenomics', 'Tokenomics reviewed', null, 'todo', 'warn'],
                    ['legal', 'Legal review', 'not started', 'todo', 'bad'],
                    ['content', 'Content calendar', 'six posts sketched', 'done', 'info'],
                ],
            ],
        ];

        foreach ($projects as $project) {
            if (DB::table('projects')->where('key', $project['key'])->exists()) {
                continue;
            }

            $projectId = (string) Str::uuid();
            DB::table('projects')->insert([
                'id' => $projectId,
                'key' => $project['key'],
                'name' => $project['name'],
                'stage' => $project['stage'],
                'owner' => $project['owner'],
                'notes' => $project['notes'],
            ]);

            foreach ($project['checklist'] as $position => [$itemKey, $title, $body, $state, $severity]) {
                DB::table('project_checklist_items')->insert([
                    'id' => (string) Str::uuid(),
                    'project_id' => $projectId,
                    'item_key' => $itemKey,
                    'title' => $title,
                    'body' => $body,
                    'state' => $state,
                    'severity' => $severity,
                    'position' => $position,
                    'done_at' => $state === 'done' ? now() : null,
                ]);
            }
        }
    }
}
