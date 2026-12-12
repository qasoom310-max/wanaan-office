<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\DeskController;
use App\Http\Controllers\FactController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\IdeaController;
use App\Http\Controllers\Mcp\ConnectionController;
use App\Http\Controllers\Mcp\OAuthController;
use App\Http\Controllers\NameController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\OfficeSwitchController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SharedReportsController;
use App\Http\Controllers\StateController;
use App\Http\Controllers\UpdateController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebsiteController;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Office\Website\WebsiteWork;
use Illuminate\Support\Facades\Route;

// The installable app's name follows the office (Wanaan Office, Kaleem Office…).
Route::get('app.webmanifest', function () {
    $manifest = (array) json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true);
    $manifest['name'] = config('office.company.office_name');
    $manifest['description'] = config('office.company.name')."'s AI team, one desk each";
    // An office under another's address (/kaleem) installs as its own app.
    $base = rtrim(request()->getBaseUrl(), '/').'/';
    $manifest['id'] = $manifest['start_url'] = $manifest['scope'] = $base;

    return response()->json($manifest, 200, ['Content-Type' => 'application/manifest+json']);
})->name('manifest');

// The owner's other offices read this one's monthly reports (with the shared key).
Route::get('shared/reports', SharedReportsController::class)->middleware('throttle:60,1')->name('shared.reports');

// Arriving from another office with a one-minute pass (see OfficeSwitch).
Route::get('enter', [OfficeSwitchController::class, 'enter'])->middleware('throttle:20,1')->name('enter');

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1');
});

Route::middleware(['auth', EnsurePasswordChanged::class])->group(function () {
    // Each person starts where their work is: the owner at My desk, Mohmd at his approvals.
    Route::get('/', fn () => redirect()->route(match (true) {
        request()->user()->isBoss() => 'desk',
        WebsiteWork::mayApprove(request()->user()) => 'website',
        default => 'office',
    }))->name('home');
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('switch/{office}', [OfficeSwitchController::class, 'go'])->middleware('can:owner')->where('office', '[a-z0-9-]+')->name('switch');
    // Connecting Claude (the /mcp connector): the owner signs in here and presses Allow.
    Route::get('oauth/authorize', [OAuthController::class, 'show'])->middleware('throttle:30,1')->name('mcp.authorize');
    Route::post('oauth/authorize', [OAuthController::class, 'decide'])->middleware('throttle:30,1')->name('mcp.authorize.decide');
    Route::get('password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('office', [OfficeController::class, 'show'])->name('office');
    Route::get('office/history', [OfficeController::class, 'history'])->name('office.history');
    Route::get('office/3d', [OfficeController::class, 'scene'])->name('office.3d');
    Route::get('office/state', [StateController::class, 'show'])->name('office.state');
    Route::post('office/chat', [ChatController::class, 'store'])->middleware('throttle:30,1')->name('office.chat');
    Route::get('office/files/{file}', [ChatController::class, 'file'])->name('office.file');

    Route::get('facts', [FactController::class, 'index'])->name('facts');
    Route::view('library', 'library.index')->middleware('can:owner')->name('library');
    Route::get('desk', [DeskController::class, 'show'])->middleware('can:boss')->name('desk');
    Route::get('website', [WebsiteController::class, 'index'])->name('website');
    Route::post('website', [WebsiteController::class, 'store'])->middleware('throttle:20,1')->name('website.store');
    Route::post('website/{job}/reply', [WebsiteController::class, 'reply'])->middleware('throttle:30,1')->name('website.reply');
    Route::post('website/{job}/change', [WebsiteController::class, 'change'])->name('website.change');
    Route::post('website/{job}/drop', [WebsiteController::class, 'drop'])->name('website.drop');
    Route::post('website/{job}/finished', [WebsiteController::class, 'finished'])->name('website.finished');
    Route::post('website/changes/{change}/approve', [WebsiteController::class, 'approve'])->name('website.approve');
    Route::post('website/changes/{change}/reject', [WebsiteController::class, 'reject'])->name('website.reject');
    Route::post('website/changes/{change}/undo', [WebsiteController::class, 'undo'])->name('website.undo');
    Route::get('website/changes/{change}/picture/{which}', [WebsiteController::class, 'shot'])->whereIn('which', ['before', 'after'])->name('website.shot');

    Route::get('updates', [UpdateController::class, 'index'])->name('updates');
    Route::get('updates/{key}', [UpdateController::class, 'show'])->where('key', '\d{4}-\d{2}-\d{2}-[a-z0-9-]+')->name('updates.show');
    Route::get('updates/{key}/images/{file}', [UpdateController::class, 'image'])
        ->where(['key' => '\d{4}-\d{2}-\d{2}-[a-z0-9-]+', 'file' => '[a-z0-9][a-z0-9-]*\.(png|jpg|jpeg|webp)'])
        ->name('updates.image');

    // The owner's decisions: only the boss answers the managers and approves (owner, 2026-12-03).
    Route::middleware('can:boss')->group(function () {
        Route::post('questions/{question}/answer', [QuestionController::class, 'answer'])->name('questions.answer');
        Route::post('it/{idea}', [IdeaController::class, 'decide'])->name('ideas.decide');
        Route::post('it/{idea}/reconsider', [IdeaController::class, 'reconsider'])->name('ideas.reconsider');
        Route::post('website-plan/{page}', [PlanController::class, 'decide'])->name('plan.decide');
        Route::get('goals', [GoalController::class, 'index'])->name('goals');
        Route::post('goals', [GoalController::class, 'store'])->name('goals.store');
        Route::post('goals/{goal}', [GoalController::class, 'update'])->name('goals.update');
        Route::get('goals/missions/{mission}', [GoalController::class, 'mission'])->name('goals.mission');
        Route::post('goals/missions/{mission}/drop', [GoalController::class, 'drop'])->name('goals.mission.drop');
    });

    Route::middleware('can:owner')->group(function () {
        // Owners' reading (not staff): what the agents asked, the IT board, the website plan, the reports.
        Route::get('questions', [QuestionController::class, 'index'])->name('questions');
        Route::get('it', [IdeaController::class, 'index'])->name('ideas');
        Route::get('website-plan', [PlanController::class, 'index'])->name('plan');
        Route::get('reports', [ReportController::class, 'index'])->name('reports');
        Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show');
        Route::get('reports/{report}/download', [ReportController::class, 'download'])->name('reports.download');
        Route::put('settings/agents', [SettingsController::class, 'agents'])->name('settings.agents');
        Route::post('office/names', [NameController::class, 'store'])->name('names.store');
        Route::post('facts', [FactController::class, 'store'])->name('facts.store');
        Route::get('users', [UserController::class, 'index'])->name('users');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::post('users/{user}/password', [UserController::class, 'resetPassword'])->name('users.reset');
        Route::post('users/{user}/role', [UserController::class, 'role'])->name('users.role');
        Route::post('users/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');
        Route::post('users/{user}/website', [UserController::class, 'website'])->name('users.website');
        Route::post('website/{job}/overrule', [WebsiteController::class, 'overrule'])->name('website.overrule');
        Route::get('settings/website-plugin', [WebsiteController::class, 'plugin'])->name('website.plugin');
        Route::put('settings/website', [SettingsController::class, 'website'])->name('settings.website');
        Route::put('settings/pictures', [SettingsController::class, 'pictures'])->name('settings.pictures');
        Route::get('settings', [SettingsController::class, 'edit'])->name('settings');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::put('settings/budget', [SettingsController::class, 'budget'])->name('settings.budget');
        Route::put('settings/erp', [SettingsController::class, 'erp'])->name('settings.erp');
        Route::delete('settings/claude/{token}', [ConnectionController::class, 'destroy'])->name('mcp.connections.destroy');
    });
});
