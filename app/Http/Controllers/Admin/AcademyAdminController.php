<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\AcademyModule;
use App\Models\AcademyQuestion;
use App\Models\AcademyOption;
use App\Models\Affiliate;
use App\Models\AffiliateAcademyProgress;


class AcademyAdminController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | MODULES
    |--------------------------------------------------------------------------
    */

    public function index()
    {
        $data['pageTitle'] = __('Academy Modules');
        $data['navAcademyModulesShowClass'] = 'active'; // for sidebar nav highlighting
        $data['modules'] = AcademyModule::orderBy('module_order')->get();

        return view('admin.academy.modules.index', $data);
    }

    public function create()
    {
        $data['pageTitle'] = __('create Module');
        $data['navAcademyModulesShowClass'] = 'active';

        return view('admin.academy.modules.create', $data);
    }

    public function store(Request $request)
    {
        $request->validate([
            'title'        => 'required|string|max:255',
            'youtube_url' => 'nullable|string',
            'duration_minutes' => 'nullable|integer',
            'content'      => 'required|string',
            'module_order' => 'required|integer',
            'is_active'    => 'nullable|boolean',
        ]);

        $module = AcademyModule::create([
            'title'        => $request->title,
            'youtube_url' => $request->youtube_url,
            'duration_minutes' => $request->duration_minutes,
            'content'      => $request->content,
            'module_order' => $request->module_order,
            'is_active'    => $request->is_active ?? 0,
        ]);

        // A new, active module → alert every affiliate so it shows in their dashboard.
        if ($module->is_active) {
            $this->notifyAffiliatesOfModule($module);
        }

        return redirect()
            ->route('admin.academy.index')
            ->with('success', 'Module created successfully.');
    }

    public function edit(AcademyModule $academy)
    {
        $data['pageTitle'] = __('Edit Module');
        $data['navAcademyModulesShowClass'] = 'active';
        $data['academy'] = $academy;

        return view('admin.academy.modules.edit', $data);
    }

    public function update(Request $request, AcademyModule $academy)
    {
        $request->validate([
            'title'        => 'required|string|max:255',
            'youtube_url' => 'nullable|string',
            'duration_minutes' => 'nullable|integer',
            'content'      => 'required|string',
            'module_order' => 'required|integer',
            'is_active'    => 'nullable|boolean',
        ]);

        $wasActive = (bool) $academy->is_active;
        $academy->update([
            'title'        => $request->title,
            'youtube_url' => $request->youtube_url,
            'duration_minutes' => $request->duration_minutes,
            'content'      => $request->content,
            'module_order' => $request->module_order,
            'is_active'    => $request->is_active ?? 0,
        ]);

        // If a module was just published (draft → active), alert affiliates.
        if (! $wasActive && $academy->is_active) {
            $this->notifyAffiliatesOfModule($academy);
        }

        return redirect()
            ->route('admin.academy.index')
            ->with('success', 'Module updated successfully.');
    }

    /**
     * Alert every affiliate that a new training module is available (shows in their
     * dashboard notification bell). Bulk insert — fail-safe, never blocks the save.
     */
    private function notifyAffiliatesOfModule(AcademyModule $module): void
    {
        try {
            // Active affiliates only — suspended and archived ones can't log in to act on it.
            $affiliateUserIds = \App\Models\User::where('role', USER_ROLE_AFFILIATE)
                ->whereHas('affiliate', fn ($q) => $q->where('status', AFFILIATE_STATUS_ACTIVE))->pluck('id');
            if ($affiliateUserIds->isEmpty() || ! \Illuminate\Support\Facades\Schema::hasTable('notifications')) {
                return;
            }
            $now  = now();
            $rows = $affiliateUserIds->map(fn ($uid) => [
                'title'      => __('New Academy module'),
                'body'       => __('A new training module “:t” is available. Complete it to stay certified.', ['t' => $module->title]),
                'url'        => route('affiliate.academy.index'),
                'image'      => null,
                'user_id'    => $uid,
                'sender_id'  => auth()->id(),
                'is_seen'    => DEACTIVATE,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            \App\Models\Notification::insert($rows);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Academy module affiliate notify failed', ['error' => $e->getMessage()]);
        }
    }

    public function destroy(AcademyModule $academy)
    {
        $academy->delete();

        return redirect()
            ->route('admin.academy.index')
            ->with('success', 'Module deleted successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | QUESTIONS (Nested Under Modules)
    |--------------------------------------------------------------------------
    */

    public function questions(AcademyModule $module)
    {
        $data['pageTitle'] = __('Manage Questions');
        $data['navAcademyModulesShowClass'] = 'active';
        $data['module'] = $module;
        $data['questions'] = $module->questions()->orderBy('question_order')->get();

        return view('admin.academy.questions.index', $data);
    }

    public function createQuestion(AcademyModule $module)
    {
        $pageTitle = __('Add Question');
        return view('admin.academy.questions.create', compact('module', 'pageTitle'));
    }

    /** Edit an existing question + its options (was delete-and-recreate only). */
    public function editQuestion(AcademyQuestion $question)
    {
        $question->load('options');
        $module    = $question->module;
        $pageTitle = __('Edit Question');
        return view('admin.academy.questions.edit', compact('question', 'module', 'pageTitle'));
    }

    public function updateQuestion(Request $request, AcademyQuestion $question)
    {
        $request->validate([
            'question'              => 'required|string|max:500',
            'question_order'        => 'required|integer',
            'options'               => 'required|array|min:2',
            'options.*.option_text' => 'required|string|max:255',
            'correct_option'        => 'required|integer',
        ]);

        DB::transaction(function () use ($request, $question) {
            $question->update([
                'question'       => $request->question,
                'question_order' => $request->question_order,
            ]);

            // Replace options wholesale (simplest correct approach — add/remove/edit + re-mark correct).
            $question->options()->delete();
            foreach ($request->options as $index => $opt) {
                $question->options()->create([
                    'option_text' => $opt['option_text'],
                    'is_correct'  => $request->correct_option == $index ? 1 : 0,
                ]);
            }
        });

        return redirect()
            ->route('admin.academy.questions', $question->module_id)
            ->with('success', __('Question updated successfully.'));
    }

    public function storeQuestion(Request $request, AcademyModule $module)
    {
        $request->validate([
            'question'              => 'required|string|max:500',
            'question_order'        => 'required|integer',
            'options'               => 'required|array|min:2',
            'options.*.option_text' => 'required|string|max:255',
            'correct_option'        => 'required|integer',
        ]);


        DB::transaction(function () use ($request, $module) {

            $question = $module->questions()->create([
                'question'       => $request->question,
                'question_order' => $request->question_order,
            ]);

            foreach ($request->options as $index => $opt) {
                $question->options()->create([
                    'option_text' => $opt['option_text'],
                    'is_correct'  => $request->correct_option == $index ? 1 : 0,
                ]);
            }
        });

        return redirect()
            ->route('admin.academy.questions', $module->id)
            ->with('success', 'Question and options created successfully.');
    }

    public function destroyQuestion(AcademyQuestion $question)
    {
        $moduleId = $question->module_id;
        $question->options()->delete();
        $question->delete();

        return redirect()
            ->route('admin.academy.questions', $moduleId)
            ->with('success', 'Question deleted successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | OPTIONS (Separate Delete Support)
    |--------------------------------------------------------------------------
    */

    public function destroyOption(AcademyOption $option)
    {
        $moduleId = $option->questions->module_id;

        $option->delete();

        return redirect()
            ->route('admin.academy.questions', $moduleId)
            ->with('success', 'Option deleted successfully.');
    }

    public function affiliatesPerformance()
    {
        $totalModules = AcademyModule::where('is_active', true)->count();

        // Build every affiliate's performance row, keep the GLOBAL summary from the full set, then
        // paginate the rows for display — so the summary cards stay accurate across all pages.
        $all = Affiliate::with(['user', 'academyProgress.module'])->orderByDesc('id')->get()
            ->map(function ($affiliate) use ($totalModules) {

            $progressNeedsReview = $affiliate->academyProgress->firstWhere('needs_review', true);

            $progress = $affiliate->academyProgress;

            $completedModules = $progress
                ->whereNotNull('completed_at')
                ->count();

            $attempts = $progress->max('attempts') ?? 0;

            $lastActivity = $progress
                ->sortByDesc('updated_at')
                ->first()?->updated_at;

            $progressPercent = $totalModules > 0
                ? round(($completedModules / $totalModules) * 100)
                : 0;

            $isCertified = $totalModules > 0 && $completedModules === $totalModules;

            // Key the badge off the ACTUAL per-module block flag ($progressNeedsReview), not just
            // "used 3 attempts" — an affiliate who took all 3 tries but PASSED the module isn't blocked
            // and must not show "Needs Review" (there's no module to reset + no admin was alerted). This
            // keeps the badge, the "Allow Retake" button, and the admin block-notification in agreement.
            $needsReview = !$isCertified && $progressNeedsReview !== null;

            return [
                'id' => $affiliate->id,
                'name' => $affiliate->user->name,
                'completed_modules' => $completedModules,
                'total_modules' => $totalModules,
                'progress_percent' => $progressPercent,
                'attempts' => $attempts,
                'certified' => $isCertified,
                'module_id' => $progressNeedsReview->module_id ?? null,
                'needs_review' => $needsReview,
                'last_activity' => $lastActivity
            ];
        });

        // Global summary — computed across ALL affiliates, independent of the visible page.
        $summary = [
            'total'        => $all->count(),
            'certified'    => $all->where('certified', true)->count(),
            'in_progress'  => $all->filter(fn ($a) => !$a['certified'] && $a['completed_modules'] > 0 && !$a['needs_review'])->count(),
            'needs_review' => $all->where('needs_review', true)->count(),
        ];

        $perPage = 20;
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage();
        $affiliates = new \Illuminate\Pagination\LengthAwarePaginator(
            $all->forPage($page, $perPage)->values(),
            $all->count(),
            $perPage,
            $page,
            ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]
        );

        return view('admin.affiliates.performance', [
            'affiliates' => $affiliates,
            'summary'    => $summary,
        ]);
    }

    public function resetAffiliateModule($affiliateId, $moduleId)
    {
        // Find the affiliate
        $affiliate = Affiliate::findOrFail($affiliateId);
    
        // Find the specific progress record for this module
        $progress = AffiliateAcademyProgress::where('affiliate_id', $affiliate->id)
            ->where('module_id', $moduleId)
            ->first();
    
        if (!$progress) {
            return back()->with('error', 'Module progress not found for this affiliate.');
        }
    
        // Reset progress for this module only
        $progress->attempts = 0;
        $progress->score = null;
        $progress->completed_at = null;
        $progress->needs_review = false;
    
        $progress->save();

        // Tell the affiliate — otherwise they have no way of knowing the block was lifted.
        // Two channels, for the two ways they might find out: an in-app BELL (if they come back),
        // and an EMAIL (the one that reaches a discouraged affiliate who already walked away).
        $moduleTitle = optional($progress->module)->title ?? __('your module');
        try {
            if ($affiliate->user_id) {
                $url = \Illuminate\Support\Facades\Route::has('affiliate.academy.index') ? route('affiliate.academy.index') : url('/');
                addNotification(
                    __('Your academy retake has been reset'),
                    __('You can now retake ":module" — give it another go.', ['module' => $moduleTitle]),
                    $url,
                    null,
                    (int) $affiliate->user_id,
                    (int) auth()->id()
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Retake reset notify failed: ' . $e->getMessage());
        }
        // Encouraging "you can continue now" email — fail-safe, never blocks the reset.
        try {
            \App\Jobs\Mail\SendAcademyRetakeResetMail::dispatch((int) $affiliate->id, $moduleTitle);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Retake reset email dispatch failed: ' . $e->getMessage());
        }

        return back()->with('success', "Module '{$progress->module->title}' has been reset. Affiliate can retake it.");
    }
    
}