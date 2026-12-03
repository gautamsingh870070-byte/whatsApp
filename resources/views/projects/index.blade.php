@extends('layouts.app')

@section('content')
<div class="page-title" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 24px;">
    <div style="display: flex; align-items: center; gap: 12px;">
        <div class="icon-bg" style="background-color: #e8f5e9; width: 48px; height: 48px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 22px; color: #10b981;">
            <i class="fa-solid fa-diagram-project"></i>
        </div>
        <div>
            <h3 style="margin: 0; font-size: 18px; color: #1e293b;">WhatsApp Projects &amp; Domain-Locked SDK</h3>
            <p style="margin: 0; font-size: 13px; color: #64748b;">Create website scripts with custom WhatsApp icon color, strict domain lock, and template permissions.</p>
        </div>
    </div>

    <button type="button" onclick="openProjectModal()" style="background-color: #10b981; border: none; color: #fff; padding: 10px 18px; border-radius: 8px; cursor: pointer; font-weight: 600; display: inline-flex; align-items: center; gap: 8px;">
        <i class="fa-solid fa-plus"></i> Create New Project
    </button>
</div>

@if(session('success'))
<div style="background-color: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-weight: 500;">
    <i class="fa-solid fa-circle-check"></i> {{ session('success') }}
</div>
@endif

@if(isset($errors) && $errors->any())
<div style="background-color: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px;">
    <ul style="margin: 0; padding-left: 18px;">
        @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
</div>
@endif

<div class="card" style="background: #fff; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); padding: 24px; overflow-x: auto; margin-bottom: 24px;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
        <h4 style="margin: 0; font-size: 16px; color: #1e293b;">Configured Projects (Domain-Wise)</h4>
        <form method="GET" action="{{ route('projects') }}" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <label for="domainFilter" style="font-size: 13px; font-weight: 600; color: #475569;">Filter Domain:</label>
            <select id="domainFilter" name="domain" onchange="this.form.submit()" style="padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; background: #fff;">
                <option value="">All Domains ({{ $allProjects->count() }})</option>
                @foreach($availableDomains as $domainOption)
                    <option value="{{ $domainOption }}" {{ $selectedDomain === $domainOption ? 'selected' : '' }}>
                        {{ $domainOption }}
                    </option>
                @endforeach
            </select>
            @if($selectedDomain !== '')
                <a href="{{ route('projects') }}" style="font-size: 12px; color: #ef4444; text-decoration: none; font-weight: 600;">Clear</a>
            @endif
        </form>
    </div>

    <table style="width: 100%; border-collapse: collapse; text-align: left; min-width: 820px;">
        <thead>
            <tr style="background-color: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Project</th>
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Allowed Domain</th>
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Icon &amp; Style</th>
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Template Permissions</th>
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Messages</th>
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Status</th>
                <th style="padding: 12px 14px; font-weight: 600; color: #475569;">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse($projects as $project)
            @php
                $projectPayload = [
                    'id' => $project->id,
                    'name' => $project->name,
                    'project_key' => $project->project_key,
                    'api_secret' => $project->api_secret,
                    'allowed_domain' => $project->allowed_domain,
                    'whatsapp_number' => $project->whatsapp_number,
                    'icon_color' => $project->icon_color,
                    'button_position' => $project->button_position,
                    'button_text' => $project->button_text,
                    'welcome_message' => $project->welcome_message,
                    'allowed_templates' => $project->allowed_templates ?? [],
                    'allow_custom_message' => $project->allow_custom_message,
                    'is_active' => $project->is_active,
                    'script_url' => url('/api/sdk/widget.js') . '?key=' . $project->project_key,
                    'send_url' => url('/api/sdk/send'),
                    'otp_send_url' => url('/api/sdk/otp/send'),
                    'otp_verify_url' => url('/api/sdk/otp/verify'),
                    'otp_resend_url' => url('/api/sdk/otp/resend'),
                    'otp_template' => (string) config('whatsapp.otp.template_name', ''),
                ];
            @endphp
            <tr style="border-bottom: 1px solid #f1f5f9;">
                <td style="padding: 14px;">
                    <div style="font-weight: 600; color: #1e293b;">{{ $project->name }}</div>
                    <div style="font-size: 12px; color: #64748b; font-family: monospace;">{{ $project->project_key }}</div>
                </td>
                <td style="padding: 14px;">
                    <a href="{{ route('projects', ['domain' => $project->allowed_domain]) }}#domain-messages" style="display: inline-flex; align-items: center; gap: 6px; background: #eff6ff; color: #1d4ed8; padding: 4px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; text-decoration: none;" title="Filter messages for {{ $project->allowed_domain }}">
                        <i class="fa-solid fa-shield-halved"></i> {{ $project->allowed_domain }}
                    </a>
                </td>
                <td style="padding: 14px;">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="width: 28px; height: 28px; border-radius: 50%; background: {{ $project->icon_color }}; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 14px;">
                            <i class="fa-brands fa-whatsapp"></i>
                        </span>
                        <div style="font-size: 12px; color: #475569;">
                            <div>{{ $project->icon_color }}</div>
                            <div style="color: #94a3b8; text-transform: capitalize;">{{ $project->button_position }}</div>
                        </div>
                    </div>
                </td>
                <td style="padding: 14px;">
                    <div style="display: flex; flex-wrap: wrap; gap: 4px; max-width: 280px;">
                        @forelse(($project->allowed_templates ?? []) as $tpl)
                            <span style="background: #f1f5f9; color: #334155; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 600;">{{ $tpl }}</span>
                        @empty
                            <span style="color: #94a3b8; font-size: 12px;">No templates</span>
                        @endforelse
                        @if($project->allow_custom_message)
                            <span style="background: #fef3c7; color: #92400e; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 600;">Custom Text</span>
                        @endif
                    </div>
                </td>
                <td style="padding: 14px;">
                    <a href="{{ route('projects', ['domain' => $project->allowed_domain]) }}#domain-messages" style="display: inline-flex; align-items: center; gap: 5px; background: #f1f5f9; color: #0f172a; padding: 4px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; text-decoration: none;">
                        <i class="fa-regular fa-envelope"></i> {{ $project->logs_count ?? 0 }}
                    </a>
                </td>
                <td style="padding: 14px;">
                    <form action="{{ route('projects.toggle', $project->id) }}" method="POST" style="display: inline;">
                        @csrf
                        <button type="submit" style="border: none; cursor: pointer; padding: 4px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; background: {{ $project->is_active ? '#dcfce7' : '#fee2e2' }}; color: {{ $project->is_active ? '#166534' : '#991b1b' }};">
                            {{ $project->is_active ? 'Active' : 'Paused' }}
                        </button>
                    </form>
                </td>
                <td style="padding: 14px; white-space: nowrap;">
                    <button type="button" onclick='openScriptModal(@json($projectPayload))' style="background: #0f172a; color: #fff; border: none; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; margin-right: 6px;">
                        <i class="fa-solid fa-code"></i> Script / SDK
                    </button>
                    <button type="button" onclick='openProjectModal(@json($projectPayload))' style="background: #e0f2fe; color: #0369a1; border: none; padding: 6px 10px; border-radius: 6px; cursor: pointer; margin-right: 4px;" title="Edit">
                        <i class="fa-solid fa-pen"></i>
                    </button>
                    <form action="{{ route('projects.destroy', $project->id) }}" method="POST" style="display: inline;" onsubmit="return confirm('Delete this project? Its script and SDK key will stop working immediately.');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" style="background: #fee2e2; color: #b91c1c; border: none; padding: 6px 10px; border-radius: 6px; cursor: pointer;" title="Delete">
                            <i class="fa-solid fa-trash"></i>
                        </button>
                    </form>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" style="padding: 40px 16px; text-align: center; color: #64748b;">
                    No projects created yet. Click <strong>Create New Project</strong> to generate a domain-locked WhatsApp script &amp; SDK key.
                </td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>

<!-- Domain-Wise Message Logs -->
<div id="domain-messages" class="card" style="background: #fff; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); padding: 24px; overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
        <div>
            <h4 style="margin: 0; font-size: 16px; color: #1e293b;">
                Domain-Wise Messages List
                @if($selectedDomain !== '')
                    <span style="margin-left: 8px; background: #eff6ff; color: #1d4ed8; padding: 3px 10px; border-radius: 999px; font-size: 12px;">{{ $selectedDomain }}</span>
                @endif
            </h4>
            <p style="margin: 4px 0 0 0; font-size: 12px; color: #64748b;">Shows every WhatsApp message sent through each Allowed Domain script or SDK.</p>
        </div>
        <a href="{{ route('history', $selectedDomain !== '' ? ['domain' => $selectedDomain] : []) }}" style="font-size: 13px; color: #0284c7; font-weight: 600; text-decoration: none;">
            View in Reports <i class="fa-solid fa-arrow-right"></i>
        </a>
    </div>

    <table style="width: 100%; border-collapse: collapse; text-align: left; min-width: 760px;">
        <thead>
            <tr style="background-color: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                <th style="padding: 11px 14px; font-weight: 600; color: #475569;">Allowed Domain</th>
                <th style="padding: 11px 14px; font-weight: 600; color: #475569;">Project</th>
                <th style="padding: 11px 14px; font-weight: 600; color: #475569;">Recipient Number</th>
                <th style="padding: 11px 14px; font-weight: 600; color: #475569;">Template / Type</th>
                <th style="padding: 11px 14px; font-weight: 600; color: #475569;">Status</th>
                <th style="padding: 11px 14px; font-weight: 600; color: #475569;">Date &amp; Time</th>
            </tr>
        </thead>
        <tbody>
            @forelse($domainLogs as $dLog)
            <tr style="border-bottom: 1px solid #f1f5f9;">
                <td style="padding: 12px 14px;">
                    <span style="background: #eff6ff; color: #1d4ed8; padding: 3px 9px; border-radius: 6px; font-size: 12px; font-weight: 600;">
                        {{ $dLog->source_domain }}
                    </span>
                </td>
                <td style="padding: 12px 14px; font-weight: 600; color: #334155;">
                    {{ $dLog->project->name ?? ($dLog->api_response['project_name'] ?? 'Project') }}
                </td>
                <td style="padding: 12px 14px; font-family: monospace; color: #1e293b;">+{{ ltrim($dLog->phone_number, '+') }}</td>
                <td style="padding: 12px 14px; color: #475569;">
                    {{ $dLog->template_name }}
                    <span style="color: #94a3b8; font-size: 11px;">({{ ucfirst($dLog->message_type ?? 'template') }})</span>
                </td>
                <td style="padding: 12px 14px;">
                    <span style="padding: 3px 9px; border-radius: 12px; font-size: 11px; font-weight: 600; background: {{ $dLog->status === 'success' ? '#dcfce7' : '#fee2e2' }}; color: {{ $dLog->status === 'success' ? '#166534' : '#991b1b' }};">
                        {{ ucfirst($dLog->status) }}
                    </span>
                </td>
                <td style="padding: 12px 14px; font-size: 12px; color: #64748b;">
                    {{ $dLog->created_at ? $dLog->created_at->format('M d, Y h:i A') : '' }}
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="6" style="padding: 28px 16px; text-align: center; color: #94a3b8;">
                    No domain-specific SDK/script messages logged yet{{ $selectedDomain !== '' ? ' for ' . $selectedDomain : '' }}.
                </td>
            </tr>
            @endforelse
        </tbody>
    </table>

    @if($domainLogs->hasPages())
    <div style="margin-top: 14px;">
        {{ $domainLogs->links('pagination::bootstrap-4') }}
    </div>
    @endif
</div>

@if(Auth::user()->isSuperAdmin() || Auth::user()->isAdmin())
@php
    $waState = $whatsappWebSummary['ui_state'] ?? 'not_connected';
    $waBadgeBg = $waState === 'connected' ? '#dcfce7' : ($waState === 'checking' ? '#fef3c7' : '#fee2e2');
    $waBadgeColor = $waState === 'connected' ? '#166534' : ($waState === 'checking' ? '#92400e' : '#991b1b');
@endphp
<!-- WhatsApp Web Chrome Extension Session Status -->
<div id="whatsapp-web-session-card" class="card" style="background: #fff; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); padding: 24px; margin-top: 24px;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 14px;">
        <div>
            <h4 style="margin: 0; font-size: 16px; color: #1e293b; display: flex; align-items: center; gap: 10px;">
                <i class="fa-brands fa-chrome" style="color: #0284c7;"></i>
                WhatsApp Web Session (Chatbot Verification)
                <span id="waWebStatusBadge" style="padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; background: {{ $waBadgeBg }}; color: {{ $waBadgeColor }};">
                    {{ $whatsappWebSummary['ui_label'] ?? 'WhatsApp Web Not Connected' }}
                </span>
            </h4>
            <p id="waWebStatusInstruction" style="margin: 6px 0 0 0; font-size: 13px; color: #475569;">
                {{ $whatsappWebSummary['instruction'] ?? 'Open https://web.whatsapp.com/ in Chrome and scan the QR code to verify your session.' }}
            </p>
        </div>

        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <button type="button" onclick="verifyWaWebNow()" style="background: #0f172a; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;">
                <i class="fa-solid fa-rotate"></i> Verify Now
            </button>
            <a href="https://web.whatsapp.com/" target="_blank" rel="noopener noreferrer" style="background: #10b981; color: #fff; padding: 8px 14px; border-radius: 6px; font-size: 12px; font-weight: 600; text-decoration: none;">
                <i class="fa-brands fa-whatsapp"></i> Open WhatsApp Web
            </a>
        </div>
    </div>

    <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; margin-bottom: 14px;">
        <input type="text" id="waExtDeviceName" placeholder="Chrome Device Name (e.g. Office Admin Chrome)" style="flex: 1; min-width: 220px; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px;">
        <button type="button" onclick="registerWaExtDevice()" style="background: #0284c7; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;">
            <i class="fa-solid fa-key"></i> Pair Chrome Extension
        </button>
    </div>

    <div id="waExtTokenResult" style="display: none; margin-bottom: 14px; padding: 12px; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; font-size: 12px; color: #065f46;">
        <div><strong>Copy these into the Chrome Extension popup (shown once):</strong></div>
        <div style="margin-top: 6px;">Backend URL: <code id="waExtBackendUrl" style="user-select: all;"></code></div>
        <div style="margin-top: 4px;">Device Token: <code id="waExtPlainToken" style="user-select: all;"></code></div>
    </div>

    <div id="waExtDevicesList" style="font-size: 13px; color: #334155;">
        @if(!empty($whatsappWebSummary['devices']) && $whatsappWebSummary['devices']->count() > 0)
            <table style="width: 100%; border-collapse: collapse; text-align: left;">
                <thead>
                    <tr style="background: #f8fafc; border-bottom: 1px solid #e2e8f0;">
                        <th style="padding: 8px 10px; font-size: 12px; color: #475569;">Device</th>
                        <th style="padding: 8px 10px; font-size: 12px; color: #475569;">Session State</th>
                        <th style="padding: 8px 10px; font-size: 12px; color: #475569;">Extension</th>
                        <th style="padding: 8px 10px; font-size: 12px; color: #475569;">Last Verified</th>
                        <th style="padding: 8px 10px; font-size: 12px; color: #475569;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($whatsappWebSummary['devices'] as $dev)
                    <tr style="border-bottom: 1px solid #f1f5f9;">
                        <td style="padding: 8px 10px; font-weight: 600;">{{ $dev->device_name }}</td>
                        <td style="padding: 8px 10px; font-family: monospace;">{{ $dev->last_status }}</td>
                        <td style="padding: 8px 10px;">{{ $dev->isOnline() ? 'Online' : 'Offline' }}</td>
                        <td style="padding: 8px 10px; color: #64748b;">{{ $dev->last_verified_at ? $dev->last_verified_at->diffForHumans() : 'Never' }}</td>
                        <td style="padding: 8px 10px;">
                            <button type="button" onclick="revokeWaExtDevice({{ $dev->id }})" style="background: #fee2e2; color: #b91c1c; border: none; padding: 4px 10px; border-radius: 4px; font-size: 11px; font-weight: 600; cursor: pointer;">Revoke</button>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <div style="color: #64748b; font-size: 12px;">No Chrome Extension paired yet. Load the <code>chrome-extension</code> folder in Chrome and pair a device above.</div>
        @endif
    </div>
</div>
@endif

<!-- Create / Edit Project Modal -->
<div id="projectModal" style="display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); z-index: 2000; overflow-y: auto; padding: 24px 12px;">
    <div style="max-width: 680px; margin: 20px auto; background: #fff; border-radius: 12px; box-shadow: 0 20px 45px rgba(0,0,0,0.2); overflow: hidden;">
        <div style="padding: 18px 24px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
            <h4 id="projectModalTitle" style="margin: 0; color: #0f172a; font-size: 16px;">Create New WhatsApp Project</h4>
            <button type="button" onclick="closeModal('projectModal')" style="background: none; border: none; font-size: 22px; color: #64748b; cursor: pointer;">&times;</button>
        </div>

        <form id="projectForm" action="{{ route('projects.store') }}" method="POST" style="padding: 24px;">
            @csrf
            <input type="hidden" name="_method" id="projectFormMethod" value="POST">

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 16px;">
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px;">Project Name *</label>
                    <input type="text" name="name" id="f_name" required placeholder="e.g. My Business Website" style="width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px;">Allowed Website URL / Domain *</label>
                    <input type="text" name="allowed_domain" id="f_allowed_domain" required placeholder="https://example.com" style="width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <small style="color: #64748b; font-size: 11px;">Any domain you enter here will be locked. Script will not run on other sites.</small>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 16px;">
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label style="font-size: 13px; font-weight: 600; color: #334155;">Receiving WhatsApp Number</label>
                        @if(!empty($activeBusinessPhone['digits']))
                        <span style="background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600;">
                            <i class="fa-solid fa-lock"></i> Locked ({{ $activeBusinessPhone['display_phone_number'] ?? $activeBusinessPhone['digits'] }})
                        </span>
                        @endif
                    </div>
                    <input type="text" name="whatsapp_number" id="f_whatsapp_number" value="{{ $activeBusinessPhone['digits'] ?? '' }}" readonly tabindex="-1" aria-readonly="true" placeholder="{{ !empty($activeBusinessPhone['digits']) ? $activeBusinessPhone['digits'] : 'e.g. 919876543210' }}" style="width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f1f5f9; color: #475569; cursor: not-allowed;">
                    <small style="color: #64748b; font-size: 11px;">
                        Locked by default to your active WhatsApp Business number{{ !empty($activeBusinessPhone['display_phone_number']) ? ': ' . $activeBusinessPhone['display_phone_number'] : '' }} (cannot be modified).
                    </small>
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px;">Icon Position</label>
                    <select name="button_position" id="f_button_position" style="width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px;">
                        <option value="right">Bottom Right</option>
                        <option value="left">Bottom Left</option>
                    </select>
                </div>
            </div>

            <div style="margin-bottom: 16px; padding: 12px 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;">
                <label style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 8px;">WhatsApp Icon Color *</label>
                <div style="display: flex; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <input type="color" id="f_color_picker" value="#25D366" oninput="syncColor(this.value)" style="width: 48px; height: 38px; border: 1px solid #cbd5e1; border-radius: 6px; padding: 2px; background: #fff; cursor: pointer; flex-shrink: 0;">
                    <input type="text" name="icon_color" id="f_icon_color" value="#25D366" required pattern="^#[0-9A-Fa-f]{6}$" oninput="syncPicker(this.value)" style="width: 110px; min-width: 0; padding: 9px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-family: monospace; background: #fff;">
                    <div style="display: inline-flex; align-items: center; gap: 8px; background: #fff; border: 1px solid #e2e8f0; padding: 4px 12px 4px 6px; border-radius: 999px;">
                        <span id="iconColorPreview" style="width: 34px; height: 34px; border-radius: 50%; background: #25D366; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 18px; box-shadow: 0 2px 6px rgba(0,0,0,0.18);">
                            <i class="fa-brands fa-whatsapp"></i>
                        </span>
                        <span style="font-size: 12px; font-weight: 600; color: #475569;">Live Icon Preview</span>
                    </div>
                </div>
                <div style="display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 10px;">
                    <span style="font-size: 11px; font-weight: 600; color: #64748b;">Quick Colors:</span>
                    @foreach(['#25D366', '#128C7E', '#0EA5E9', '#2563EB', '#7C3AED', '#EC4899', '#F97316', '#EF4444', '#0F172A'] as $preset)
                        <button type="button" onclick="syncColor('{{ $preset }}')" title="{{ $preset }}" style="width: 24px; height: 24px; border-radius: 50%; background: {{ $preset }}; border: 2px solid #fff; box-shadow: 0 0 0 1px #cbd5e1; cursor: pointer;"></button>
                    @endforeach
                </div>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 16px;">
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px;">Widget Header / Title</label>
                    <input type="text" name="button_text" id="f_button_text" value="Chat with us" style="width: 100%; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px;">Welcome Message</label>
                    <input type="text" name="welcome_message" id="f_welcome_message" value="Hello! How can we help you today?" style="width: 100%; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px;">
                </div>
            </div>

            <div style="margin-bottom: 16px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <label style="font-size: 13px; font-weight: 600; color: #334155;">Allowed Templates (SDK &amp; Script Permissions)</label>
                    <button type="button" onclick="toggleAllTemplates()" style="background: none; border: none; color: #2563eb; font-size: 12px; font-weight: 600; cursor: pointer;">Toggle All</button>
                </div>
                <div style="max-height: 170px; overflow-y: auto; border: 1px solid #cbd5e1; border-radius: 8px; padding: 10px 12px; display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 8px; background: #f8fafc;">
                    @forelse($metaTemplates as $tpl)
                        @php
                            $tplName = $tpl['name'] ?? '';
                            $tplLang = $tpl['language'] ?? 'en_US';
                            $tplStatus = $tpl['status'] ?? '';
                        @endphp
                        @if($tplName !== '')
                        <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; color: #1e293b; cursor: pointer;">
                            <input type="checkbox" class="tpl-checkbox" name="allowed_templates[]" value="{{ $tplName }}">
                            <span>{{ $tplName }} <small style="color: #64748b;">({{ $tplLang }} · {{ $tplStatus }})</small></span>
                        </label>
                        @endif
                    @empty
                        <div style="color: #64748b; font-size: 13px;">No Meta templates found.</div>
                    @endforelse
                </div>
            </div>

            <div style="display: flex; flex-wrap: wrap; gap: 20px; margin-bottom: 20px;">
                <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #334155; cursor: pointer;">
                    <input type="checkbox" name="allow_custom_message" id="f_allow_custom_message" value="1">
                    Allow Custom Plain Text Message via SDK/API
                </label>
                <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #334155; cursor: pointer;">
                    <input type="checkbox" name="is_active" id="f_is_active" value="1" checked>
                    Project Active
                </label>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closeModal('projectModal')" style="background: #f1f5f9; color: #334155; border: none; padding: 10px 18px; border-radius: 6px; font-weight: 600; cursor: pointer;">Cancel</button>
                <button type="submit" style="background: #10b981; color: #fff; border: none; padding: 10px 22px; border-radius: 6px; font-weight: 600; cursor: pointer;">Save Project</button>
            </div>
        </form>
    </div>
</div>

<!-- Script & SDK Modal -->
<div id="scriptModal" style="display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); z-index: 2000; overflow-y: auto; padding: 24px 12px;">
    <div style="max-width: 720px; margin: 20px auto; background: #fff; border-radius: 12px; box-shadow: 0 20px 45px rgba(0,0,0,0.2); overflow: hidden;">
        <div style="padding: 18px 24px; background: #0f172a; color: #fff; display: flex; justify-content: space-between; align-items: center;">
            <h4 id="scriptModalTitle" style="margin: 0; font-size: 16px;">Script &amp; SDK Integration</h4>
            <button type="button" onclick="closeModal('scriptModal')" style="background: none; border: none; font-size: 22px; color: #cbd5e1; cursor: pointer;">&times;</button>
        </div>

        <div style="padding: 24px;">
            <div id="scriptDomainBadge" style="margin-bottom: 16px; background: #eff6ff; color: #1d4ed8; padding: 10px 14px; border-radius: 8px; font-size: 13px; font-weight: 600;"></div>

            <div style="margin-bottom: 18px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <strong style="font-size: 13px; color: #1e293b;">1. Website Embed Script (Paste before &lt;/body&gt;)</strong>
                    <button type="button" onclick="copyText('embedCode')" style="background: #10b981; color: #fff; border: none; padding: 4px 10px; border-radius: 4px; font-size: 12px; cursor: pointer;">Copy</button>
                </div>
                <textarea id="embedCode" readonly rows="2" style="width: 100%; font-family: monospace; font-size: 12px; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc;"></textarea>
            </div>

            <div style="margin-bottom: 18px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <strong style="font-size: 13px; color: #1e293b;">2. JavaScript SDK Usage (Templates, Click-to-Chat &amp; WhatsApp OTP)</strong>
                    <button type="button" onclick="copyText('jsSdkCode')" style="background: #334155; color: #fff; border: none; padding: 4px 10px; border-radius: 4px; font-size: 12px; cursor: pointer;">Copy</button>
                </div>
                <textarea id="jsSdkCode" readonly rows="8" style="width: 100%; font-family: monospace; font-size: 12px; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc;"></textarea>
            </div>

            <div style="margin-bottom: 18px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <strong style="font-size: 13px; color: #1e293b;">3. Server API / PHP SDK Credentials (Messages &amp; OTP Endpoints)</strong>
                    <button type="button" onclick="copyText('apiSdkCode')" style="background: #334155; color: #fff; border: none; padding: 4px 10px; border-radius: 4px; font-size: 12px; cursor: pointer;">Copy</button>
                </div>
                <textarea id="apiSdkCode" readonly rows="12" style="width: 100%; font-family: monospace; font-size: 12px; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc;"></textarea>
            </div>

            <div style="padding: 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 10px;">
                    <strong style="font-size: 13px; color: #0f172a;"><i class="fa-solid fa-shield-halved" style="color: #10b981;"></i> 4. Test WhatsApp OTP SDK</strong>
                    <span id="sdkOtpTemplateBadge" style="font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; background: #e2e8f0; color: #334155;"></span>
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 8px;">
                    <input type="text" id="sdkTestOtpPhone" placeholder="Mobile (e.g. 919876543210)" style="flex: 1; min-width: 180px; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12.5px;">
                    <button type="button" onclick="testProjectSdkOtp('send')" style="background: #10b981; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;">Send OTP</button>
                    <button type="button" onclick="testProjectSdkOtp('resend')" style="background: #334155; color: #fff; border: none; padding: 8px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;">Resend</button>
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <input type="text" id="sdkTestOtpCode" placeholder="Enter 6-digit OTP" maxlength="6" style="flex: 1; min-width: 150px; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12.5px;">
                    <button type="button" onclick="testProjectSdkOtp('verify')" style="background: #0284c7; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;">Verify OTP</button>
                </div>
                <div id="sdkTestOtpResult" style="display: none; margin-top: 8px; padding: 8px 10px; border-radius: 6px; font-size: 12px;"></div>
            </div>
        </div>
    </div>
</div>

<script>
    var RUNNING_APP_WA_NUMBER = @json($activeBusinessPhone['digits'] ?? '');
    var currentScriptProject = null;

    function closeModal(id) {
        document.getElementById(id).style.display = 'none';
    }

    function syncColor(val) {
        document.getElementById('f_color_picker').value = val;
        document.getElementById('f_icon_color').value = val;
        document.getElementById('iconColorPreview').style.background = val;
    }

    function syncPicker(val) {
        if (/^#[0-9A-Fa-f]{6}$/.test(val)) {
            document.getElementById('f_color_picker').value = val;
            document.getElementById('iconColorPreview').style.background = val;
        }
    }

    function toggleAllTemplates() {
        var boxes = document.querySelectorAll('.tpl-checkbox');
        var allChecked = Array.from(boxes).every(function (cb) { return cb.checked; });
        boxes.forEach(function (cb) { cb.checked = !allChecked; });
    }

    function openProjectModal(project) {
        var form = document.getElementById('projectForm');
        var method = document.getElementById('projectFormMethod');
        var title = document.getElementById('projectModalTitle');
        var boxes = document.querySelectorAll('.tpl-checkbox');

        boxes.forEach(function (cb) { cb.checked = false; });

        if (project) {
            title.textContent = 'Edit Project: ' + project.name;
            form.action = '/projects/' + project.id;
            method.value = 'PUT';
            document.getElementById('f_name').value = project.name || '';
            document.getElementById('f_allowed_domain').value = project.allowed_domain || '';
            document.getElementById('f_whatsapp_number').value = RUNNING_APP_WA_NUMBER || project.whatsapp_number || '';
            syncColor(project.icon_color || '#25D366');
            document.getElementById('f_button_position').value = project.button_position || 'right';
            document.getElementById('f_button_text').value = project.button_text || 'Chat with us';
            document.getElementById('f_welcome_message').value = project.welcome_message || '';
            document.getElementById('f_allow_custom_message').checked = !!project.allow_custom_message;
            document.getElementById('f_is_active').checked = !!project.is_active;

            var allowed = Array.isArray(project.allowed_templates) ? project.allowed_templates : [];
            boxes.forEach(function (cb) {
                cb.checked = allowed.indexOf(cb.value) !== -1;
            });
        } else {
            title.textContent = 'Create New WhatsApp Project';
            form.action = "{{ route('projects.store') }}";
            method.value = 'POST';
            form.reset();
            document.getElementById('f_whatsapp_number').value = RUNNING_APP_WA_NUMBER || '';
            syncColor('#25D366');
            document.getElementById('f_is_active').checked = true;
        }

        document.getElementById('projectModal').style.display = 'block';
    }

    function openScriptModal(project) {
        currentScriptProject = project;
        document.getElementById('scriptModalTitle').textContent = 'Script & SDK: ' + project.name;
        document.getElementById('scriptDomainBadge').innerHTML =
            '<i class="fa-solid fa-lock"></i> Locked Domain: <strong>' + escHtml(project.allowed_domain) + '</strong>' +
            ' &nbsp;|&nbsp; Allowed Templates: <strong>' + (project.allowed_templates.length ? escHtml(project.allowed_templates.join(', ')) : 'None') + '</strong>';

        document.getElementById('embedCode').value =
            '<script src="' + project.script_url + '" defer><\/script>';

        var sampleTpl = project.allowed_templates.length ? project.allowed_templates[0] : 'hello_world';
        document.getElementById('jsSdkCode').value =
            "// Runs ONLY on " + project.allowed_domain + "\n" +
            "// 1) Send WhatsApp OTP (6-digit Auth Template)\n" +
            "WhatsAppProjectSDK.sendOtp('919876543210').then(res => console.log(res));\n" +
            "// 2) Verify WhatsApp OTP\n" +
            "WhatsAppProjectSDK.verifyOtp('919876543210', '123456').then(res => console.log(res));\n" +
            "// 3) Send Template or Open Click-to-Chat\n" +
            "WhatsAppProjectSDK.sendTemplate('919634543853', '" + sampleTpl + "', 'en_US', []).then(res => console.log(res));\n" +
            "WhatsAppProjectSDK.openChat('Hello!');";

        document.getElementById('apiSdkCode').value =
            "POST " + project.send_url + "\n" +
            "POST " + project.otp_send_url + "   (Body: {\"phone\":\"919876543210\"})\n" +
            "POST " + project.otp_verify_url + " (Body: {\"phone\":\"919876543210\",\"otp\":\"123456\"})\n" +
            "POST " + project.otp_resend_url + " (Body: {\"phone\":\"919876543210\"})\n" +
            "Headers:\n" +
            "  X-Project-Key: " + project.project_key + "\n" +
            "  X-Project-Secret: " + project.api_secret + "\n" +
            "  X-Project-Domain: " + project.allowed_domain + "\n" +
            "Sample Template Body (JSON):\n" +
            '  {"to":"919634543853","type":"template","template_name":"' + sampleTpl + '","language":"en_US"}';

        var tplBadge = document.getElementById('sdkOtpTemplateBadge');
        if (tplBadge) {
            if (project.otp_template) {
                tplBadge.textContent = 'Auth Template: ' + project.otp_template;
                tplBadge.style.background = '#dcfce7';
                tplBadge.style.color = '#166534';
            } else {
                tplBadge.textContent = 'Set WHATSAPP_OTP_TEMPLATE in .env';
                tplBadge.style.background = '#fef3c7';
                tplBadge.style.color = '#92400e';
            }
        }
        var otpResBox = document.getElementById('sdkTestOtpResult');
        if (otpResBox) otpResBox.style.display = 'none';

        document.getElementById('scriptModal').style.display = 'block';
    }

    function testProjectSdkOtp(action) {
        if (!currentScriptProject) return;
        var phone = (document.getElementById('sdkTestOtpPhone').value || '').trim();
        var code = (document.getElementById('sdkTestOtpCode').value || '').trim();
        var out = document.getElementById('sdkTestOtpResult');
        var url = action === 'verify'
            ? currentScriptProject.otp_verify_url
            : (action === 'resend' ? currentScriptProject.otp_resend_url : currentScriptProject.otp_send_url);
        var payload = action === 'verify' ? { phone: phone, otp: code } : { phone: phone };

        out.style.display = 'block';
        out.style.background = '#e2e8f0';
        out.style.color = '#334155';
        out.textContent = 'Processing ' + action + '...';

        fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Project-Key': currentScriptProject.project_key,
                'X-Project-Secret': currentScriptProject.api_secret,
                'X-Project-Domain': currentScriptProject.allowed_domain
            },
            body: JSON.stringify(payload)
        })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, data: d }; }); })
        .then(function (res) {
            var d = res.data || {};
            var isOk = res.ok && (d.success || d.verified);
            out.style.background = isOk ? '#dcfce7' : '#fee2e2';
            out.style.color = isOk ? '#166534' : '#991b1b';
            out.textContent = (d.message || JSON.stringify(d)) + (d.error_code ? ' [' + d.error_code + ']' : '');
        })
        .catch(function () {
            out.style.background = '#fee2e2';
            out.style.color = '#991b1b';
            out.textContent = 'Request failed.';
        });
    }

    function copyText(elementId) {
        var el = document.getElementById(elementId);
        el.select();
        el.setSelectionRange(0, 99999);
        navigator.clipboard.writeText(el.value);
    }

    function escHtml(val) {
        return String(val == null ? '' : val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function applyWaWebSummary(data) {
        var badge = document.getElementById('waWebStatusBadge');
        var instr = document.getElementById('waWebStatusInstruction');
        var list = document.getElementById('waExtDevicesList');
        if (!badge || !data) return;

        badge.textContent = data.ui_label || 'WhatsApp Web Not Connected';
        if (data.ui_state === 'connected') {
            badge.style.background = '#dcfce7';
            badge.style.color = '#166534';
        } else if (data.ui_state === 'checking') {
            badge.style.background = '#fef3c7';
            badge.style.color = '#92400e';
        } else {
            badge.style.background = '#fee2e2';
            badge.style.color = '#991b1b';
        }
        if (instr && data.instruction) {
            instr.textContent = data.instruction;
        }
        if (list && Array.isArray(data.devices)) {
            if (data.devices.length === 0) {
                list.innerHTML = '<div style="color: #64748b; font-size: 12px;">No Chrome Extension paired yet. Load the <code>chrome-extension</code> folder in Chrome and pair a device above.</div>';
            } else {
                var rows = data.devices.map(function (d) {
                    return '<tr style="border-bottom: 1px solid #f1f5f9;">' +
                        '<td style="padding: 8px 10px; font-weight: 600;">' + escHtml(d.device_name) + '</td>' +
                        '<td style="padding: 8px 10px; font-family: monospace;">' + escHtml(d.last_status || 'UNKNOWN') + '</td>' +
                        '<td style="padding: 8px 10px;">' + (d.is_online ? 'Online' : 'Offline') + '</td>' +
                        '<td style="padding: 8px 10px; color: #64748b;">' + escHtml(d.last_verified_at || 'Never') + '</td>' +
                        '<td style="padding: 8px 10px;"><button type="button" onclick="revokeWaExtDevice(' + Number(d.id) + ')" style="background: #fee2e2; color: #b91c1c; border: none; padding: 4px 10px; border-radius: 4px; font-size: 11px; font-weight: 600; cursor: pointer;">Revoke</button></td>' +
                    '</tr>';
                }).join('');
                list.innerHTML = '<table style="width: 100%; border-collapse: collapse; text-align: left;"><thead><tr style="background: #f8fafc; border-bottom: 1px solid #e2e8f0;"><th style="padding: 8px 10px; font-size: 12px; color: #475569;">Device</th><th style="padding: 8px 10px; font-size: 12px; color: #475569;">Session State</th><th style="padding: 8px 10px; font-size: 12px; color: #475569;">Extension</th><th style="padding: 8px 10px; font-size: 12px; color: #475569;">Last Verified</th><th style="padding: 8px 10px; font-size: 12px; color: #475569;">Action</th></tr></thead><tbody>' + rows + '</tbody></table>';
            }
        }
    }

    function refreshWaWebStatus() {
        if (!document.getElementById('waWebStatusBadge')) return;
        fetch('{{ route("whatsapp.web.status") }}', { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(applyWaWebSummary)
            .catch(function () {});
    }

    function verifyWaWebNow() {
        var badge = document.getElementById('waWebStatusBadge');
        if (badge) {
            badge.textContent = 'Checking Connection';
            badge.style.background = '#fef3c7';
            badge.style.color = '#92400e';
        }
        fetch('{{ route("whatsapp.web.verify") }}', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        })
            .then(function (r) { return r.json(); })
            .then(function () { refreshWaWebStatus(); })
            .catch(function () { refreshWaWebStatus(); });
    }

    function registerWaExtDevice() {
        var nameInput = document.getElementById('waExtDeviceName');
        var deviceName = (nameInput ? nameInput.value : '').trim() || 'Admin Chrome';
        fetch('{{ route("whatsapp.web.devices.register") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ device_name: deviceName, is_primary: true })
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && data.success) {
                    document.getElementById('waExtBackendUrl').textContent = data.backend_url;
                    document.getElementById('waExtPlainToken').textContent = data.device_token;
                    document.getElementById('waExtTokenResult').style.display = 'block';
                    if (nameInput) nameInput.value = '';
                    refreshWaWebStatus();
                }
            });
    }

    function revokeWaExtDevice(id) {
        fetch('/whatsapp-web-session/devices/' + Number(id), {
            method: 'DELETE',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        })
            .then(function () { refreshWaWebStatus(); });
    }

    if (document.getElementById('waWebStatusBadge')) {
        setInterval(refreshWaWebStatus, 10000);
    }
</script>
@endsection
