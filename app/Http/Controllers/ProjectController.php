<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppLog;
use App\Models\WhatsAppProject;
use App\Services\WhatsAppWebSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Whatsapp\WhatsappSdk\Services\MessageService;
use Whatsapp\WhatsappSdk\Services\TemplateService;

class ProjectController extends Controller
{
    public function index(
        Request $request,
        TemplateService $templateService,
        MessageService $messageService,
        WhatsAppWebSessionService $sessionService
    ): View
    {
        $user = Auth::user();
        $selectedDomain = trim((string) $request->query('domain', ''));

        $allProjectsQuery = WhatsAppProject::with('user')->withCount('logs')->latest();
        if (!$user->isSuperAdmin()) {
            $allProjectsQuery->where('user_id', $user->id);
        }

        $allProjects = $allProjectsQuery->get();
        $availableDomains = $allProjects->pluck('allowed_domain')->filter()->unique()->values();

        $projects = $selectedDomain !== ''
            ? $allProjects->where('allowed_domain', $selectedDomain)->values()
            : $allProjects;

        $domainLogsQuery = WhatsAppLog::with('project')
            ->whereNotNull('source_domain')
            ->latest();

        if (!$user->isSuperAdmin()) {
            $domainLogsQuery->where('user_id', $user->id);
        }

        if ($selectedDomain !== '') {
            $domainLogsQuery->where('source_domain', $selectedDomain);
        }

        $domainLogs = $domainLogsQuery->paginate(10)->withQueryString();

        $metaTemplates = $templateService->listTemplates();
        $activeBusinessPhone = $messageService->getBusinessPhoneInfo();
        $whatsappWebSummary = $sessionService->getAdminStatusSummary($user->isSuperAdmin() ? null : $user->id);

        return view('projects.index', compact(
            'projects',
            'allProjects',
            'availableDomains',
            'selectedDomain',
            'domainLogs',
            'metaTemplates',
            'activeBusinessPhone',
            'whatsappWebSummary'
        ));
    }

    public function store(Request $request, MessageService $messageService): RedirectResponse
    {
        $data = $this->validateProject($request);

        $domain = WhatsAppProject::normalizeDomain($data['allowed_domain']);
        if ($domain === '') {
            return back()
                ->withErrors(['allowed_domain' => 'Please enter a valid website URL or domain (e.g. https://example.com).'])
                ->withInput();
        }

        $whatsappNumber = $this->resolveWhatsappNumber($data['whatsapp_number'] ?? null, $messageService);
        if (!empty($data['whatsapp_number']) && $whatsappNumber === '') {
            return back()
                ->withErrors(['whatsapp_number' => 'Please enter a valid WhatsApp phone number (7-15 digits with country code).'])
                ->withInput();
        }

        WhatsAppProject::create([
            'user_id' => Auth::id(),
            'name' => $data['name'],
            'project_key' => 'proj_' . Str::lower(Str::random(24)),
            'api_secret' => 'sec_' . Str::lower(Str::random(32)),
            'allowed_domain' => $domain,
            'whatsapp_number' => $whatsappNumber,
            'icon_color' => $data['icon_color'],
            'button_position' => $data['button_position'],
            'button_text' => $data['button_text'] ?: 'Chat with us',
            'welcome_message' => $data['welcome_message'] ?: 'Hello! How can we help you today?',
            'allowed_templates' => array_values($data['allowed_templates'] ?? []),
            'allow_custom_message' => $request->boolean('allow_custom_message'),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('projects')->with('success', 'WhatsApp Project created successfully!');
    }

    public function update(Request $request, int $id, MessageService $messageService): RedirectResponse
    {
        $project = $this->findAuthorizedProject($id);
        $data = $this->validateProject($request);

        $domain = WhatsAppProject::normalizeDomain($data['allowed_domain']);
        if ($domain === '') {
            return back()
                ->withErrors(['allowed_domain' => 'Please enter a valid website URL or domain.'])
                ->withInput();
        }

        $whatsappNumber = $this->resolveWhatsappNumber($data['whatsapp_number'] ?? null, $messageService);
        if (!empty($data['whatsapp_number']) && $whatsappNumber === '') {
            return back()
                ->withErrors(['whatsapp_number' => 'Please enter a valid WhatsApp phone number (7-15 digits with country code).'])
                ->withInput();
        }

        $project->update([
            'name' => $data['name'],
            'allowed_domain' => $domain,
            'whatsapp_number' => $whatsappNumber,
            'icon_color' => $data['icon_color'],
            'button_position' => $data['button_position'],
            'button_text' => $data['button_text'] ?: 'Chat with us',
            'welcome_message' => $data['welcome_message'] ?: 'Hello! How can we help you today?',
            'allowed_templates' => array_values($data['allowed_templates'] ?? []),
            'allow_custom_message' => $request->boolean('allow_custom_message'),
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('projects')->with('success', 'Project updated successfully!');
    }

    public function toggle(int $id): RedirectResponse
    {
        $project = $this->findAuthorizedProject($id);
        $project->update(['is_active' => !$project->is_active]);

        return redirect()->route('projects')->with('success', 'Project status updated.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $project = $this->findAuthorizedProject($id);
        $project->delete();

        return redirect()->route('projects')->with('success', 'Project deleted successfully.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateProject(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:120',
            'allowed_domain' => 'required|string|max:255',
            'whatsapp_number' => 'nullable|string|max:25',
            'icon_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'button_position' => 'required|in:left,right',
            'button_text' => 'nullable|string|max:100',
            'welcome_message' => 'nullable|string|max:500',
            'allowed_templates' => 'nullable|array',
            'allowed_templates.*' => 'string|max:120',
        ]);
    }

    protected function findAuthorizedProject(int $id): WhatsAppProject
    {
        $project = WhatsAppProject::findOrFail($id);
        $user = Auth::user();

        if (!$user->isSuperAdmin() && (int) $project->user_id !== (int) $user->id) {
            abort(403, 'Unauthorized access to this project.');
        }

        return $project;
    }

    protected function resolveWhatsappNumber(?string $rawNumber, MessageService $messageService): string
    {
        $runningNumber = '';
        try {
            $runningNumber = $messageService->getBusinessPhoneNumber();
        } catch (\Throwable $e) {
            $runningNumber = '';
        }

        if ($runningNumber !== '' && $messageService->isValidWhatsAppPhone($runningNumber)) {
            return $messageService->normalizePhoneNumber($runningNumber);
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $rawNumber) ?? '';

        if ($digits === '') {
            return '';
        }

        if (!$messageService->isValidWhatsAppPhone($digits)) {
            return '';
        }

        return $messageService->normalizePhoneNumber($digits);
    }
}

