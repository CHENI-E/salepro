<?php

namespace Modules\Project\Tests\Unit;

use PHPUnit\Framework\TestCase;

class TaskDetailsActionContractTest extends TestCase
{
    public function test_every_task_mutation_form_has_its_own_post_action_and_csrf_token(): void
    {
        $view = file_get_contents(__DIR__ . '/../../Resources/views/backend/task/details.blade.php');

        foreach ([
            'assigned_form' => "route('tasks.assigned', \$task)",
            'discussions_form' => "route('task_discussions.store', \$task)",
            'progress_form' => "route('task_progress.store', \$task)",
            'files_form' => "route('task_files.store', \$task)",
            'note_form' => "route('task_notes.store', \$task)",
        ] as $formId => $route) {
            $this->assertMatchesRegularExpression(
                '/<form[^>]+method="post"[^>]+action="\{\{ ' . preg_quote($route, '/') . ' \}\}"[^>]+id="' . $formId . '"/s',
                $view,
                "{$formId} must fall back to its mutation route when JavaScript is unavailable."
            );
        }

        $this->assertSame(5, substr_count($view, '@csrf'));
        $this->assertSame(5, substr_count($view, 'url: this.action'));
        $this->assertStringNotContainsString('bug_status_form', $view);
    }

    public function test_task_deletes_use_named_delete_routes_with_csrf(): void
    {
        $view = file_get_contents(__DIR__ . '/../../Resources/views/backend/task/details.blade.php');
        $routes = file_get_contents(__DIR__ . '/../../Routes/web.php');

        $this->assertStringContainsString("route('task_discussions.destroy', ':id')", $view);
        $this->assertStringContainsString("route('task_files.destroy', ':id')", $view);
        $this->assertGreaterThanOrEqual(2, substr_count($view, "method: 'DELETE'"));
        $this->assertGreaterThanOrEqual(2, substr_count($view, 'data: {_token: "{{ csrf_token() }}"}'));
        $this->assertStringContainsString("Route::delete('tasks/{id}/discussions'", $routes);
        $this->assertStringContainsString("Route::delete('tasks/{id}/files'", $routes);
        $this->assertStringNotContainsString("Route::get('tasks/{id}/delete_discussions'", $routes);
        $this->assertStringNotContainsString("Route::get('tasks/{id}/delete_files'", $routes);
    }

    public function test_all_four_task_tabs_keep_their_ajax_handlers_and_list_loaders_active(): void
    {
        $view = file_get_contents(__DIR__ . '/../../Resources/views/backend/task/details.blade.php');

        foreach (['progress_form', 'discussions_form', 'files_form', 'note_form'] as $formId) {
            $this->assertStringContainsString("$('#{$formId}').on('submit'", $view);
        }

        $this->assertStringContainsString("route('task_discussions.index',\$task)", $view);
        $this->assertStringContainsString("route('task_files.index',\$task)", $view);
        $this->assertStringContainsString("$('#discussions-tab').trigger('click')", $view);
        $this->assertStringNotContainsString('then(function(confirmed) { if (confirmed) {', $view);
        $this->assertSame(2, substr_count($view, 'if (!confirmed)'));
        $this->assertGreaterThanOrEqual(5, substr_count($view, 'error: showRequestError'));
        $this->assertStringNotContainsString('alert alert-success', $view);
        $this->assertStringNotContainsString('alert alert-danger', $view);
        $this->assertStringContainsString('SaleProToast.success(data.success)', $view);
    }

    public function test_progress_and_notes_are_recorded_and_rendered_as_history(): void
    {
        $view = file_get_contents(__DIR__ . '/../../Resources/views/backend/task/details.blade.php');
        $controller = file_get_contents(__DIR__ . '/../../Http/Controllers/TaskController.php');
        $task = file_get_contents(__DIR__ . '/../../Entities/Task.php');
        $migration = file_get_contents(__DIR__ . '/../../Database/Migrations/2026_10_04_000000_create_task_activity_logs_table.php');

        $this->assertStringContainsString('id="progress-history"', $view);
        $this->assertStringContainsString('id="note-history"', $view);
        $this->assertStringContainsString('name="task_progress"', $view);
        $this->assertStringContainsString("'type' => 'progress'", $controller);
        $this->assertStringContainsString("'type' => 'note'", $controller);
        $this->assertStringContainsString("'activity_html'", $controller);
        $this->assertStringContainsString('function activityLogs()', $task);
        $this->assertStringContainsString("Schema::create('task_activity_logs'", $migration);
    }

    public function test_task_tab_mutations_redirect_html_forms_and_return_json_to_ajax(): void
    {
        $discussionController = file_get_contents(__DIR__ . '/../../Http/Controllers/TaskDiscussionController.php');
        $fileController = file_get_contents(__DIR__ . '/../../Http/Controllers/TaskFileController.php');
        $taskController = file_get_contents(__DIR__ . '/../../Http/Controllers/TaskController.php');

        foreach ([$discussionController, $fileController, $taskController] as $controller) {
            $this->assertStringContainsString('$request->ajax() || $request->expectsJson()', $controller);
            $this->assertStringContainsString("redirect()->route('tasks.show', \$task)", $controller);
        }
    }

    public function test_project_and_task_modal_submissions_use_toasts_for_success_and_errors(): void
    {
        foreach ([
            'project' => __DIR__ . '/../../Resources/views/backend/project/index.blade.php',
            'task' => __DIR__ . '/../../Resources/views/backend/task/index.blade.php',
        ] as $type => $path) {
            $view = file_get_contents($path);

            $this->assertGreaterThanOrEqual(2, substr_count($view, 'SaleProToast.success(data.success)'), "{$type} create and edit success responses must use toasts.");
            $this->assertStringContainsString('SaleProToast.error(message)', $view, "{$type} validation errors must use toasts.");
            $this->assertGreaterThanOrEqual(2, substr_count($view, 'error: showRequestError'), "{$type} create and edit request failures must use toasts.");
            $this->assertStringNotContainsString('id="form_result"', $view);
            $this->assertStringNotContainsString('id="edit_form_result"', $view);
        }
    }
}
