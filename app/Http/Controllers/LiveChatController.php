<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppLog;
use App\Models\Contact;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class LiveChatController extends Controller
{
    protected $whatsAppService;

    public function __construct(WhatsAppService $whatsAppService)
    {
        $this->whatsAppService = $whatsAppService;
    }

    /**
     * Build structured conversations from Database logs & contacts
     */
    private function buildConversationsData()
    {
        $user = Auth::user();
        $userIds = [];

        if (!$user->isSuperAdmin()) {
            if ($user->isAdmin()) {
                $clientIds = \App\Models\User::where('created_by', $user->id)->pluck('id')->toArray();
                $userIds = array_merge([$user->id], $clientIds);
            } else {
                $userIds = [$user->id];
            }
        }

        // Fetch Contacts safely
        $contacts = collect();
        $allowedPhones = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('contacts')) {
                $contactsQuery = Contact::query();
                if (!$user->isSuperAdmin()) {
                    $contactsQuery->whereIn('user_id', $userIds);
                }
                $contactsList = $contactsQuery->get();
                $contacts = $contactsList->keyBy('phone');
                $allowedPhones = $contactsList->pluck('phone')->toArray();
            }
        } catch (\Exception $e) {
            $contacts = collect();
        }

        // Fetch all WhatsApp Logs (exclude internal OTP authentication logs from Live Chat bubbles)
        $logsQuery = WhatsAppLog::latest()->where(function ($q) {
            $q->whereNull('message_type')
              ->orWhere('message_type', '!=', 'authentication_otp');
        });
        if (!$user->isSuperAdmin()) {
            $logsQuery->where(function ($q) use ($user, $userIds, $allowedPhones) {
                $q->whereIn('user_id', $userIds)
                  ->orWhere(function ($subQ) use ($user, $allowedPhones) {
                      $subQ->whereNull('user_id');
                      if ($user->isAdmin()) {
                          return;
                      }
                      if (!empty($allowedPhones)) {
                          $subQ->whereIn('phone_number', $allowedPhones);
                      } else {
                          $subQ->whereRaw('1 = 0');
                      }
                  });
            });
        }
        $logs = $logsQuery->get();

        $conversations = [];
        $avatarColors = ['#6366f1', '#06b6d4', '#ec4899', '#f59e0b', '#10b981', '#8b5cf6', '#3b82f6', '#ef4444', '#14b8a6'];
        $colorIndex = 0;

        $activeCount = 0;
        $requestingCount = 0;
        $intervenedCount = 0;
        $archivedCount = 0;
        $archiveCutoff = now()->subDays(7)->timestamp;

        foreach ($logs as $log) {
            $phone = $log->phone_number;
            
            if (!isset($conversations[$phone])) {
                $contactModel = $contacts->get($phone) ?? $contacts->get('+' . $phone);
                
                $displayName = '+' . $phone;
                $isSaved = false;
                
                if ($contactModel && $contactModel->name) {
                    if (!$contactModel->is_manually_saved && str_starts_with($contactModel->name, 'Contact ')) {
                        $displayName = '+' . $phone;
                        $isSaved = false;
                    } else {
                        $displayName = $contactModel->name;
                        $isSaved = $contactModel->is_manually_saved;
                    }
                } else {
                    // Display the full phone number with + sign
                    $displayName = '+' . $phone;
                }

                $initial = strtoupper(substr($displayName, 0, 1));
                if (!preg_match('/[A-Za-z0-9]/', $initial)) {
                    $initial = 'C';
                }

                $color = $avatarColors[$colorIndex % count($avatarColors)];
                $colorIndex++;

                // Determine Category: active, requesting, intervened
                $category = 'active';
                if ($log->template_name === 'live_chat_reply') {
                    $category = 'intervened';
                } elseif ($log->status === 'failed' || $log->status === 'pending') {
                    $category = 'requesting';
                }

                $lastActivityTs = $log->created_at ? $log->created_at->timestamp : now()->timestamp;

                $conversations[$phone] = [
                    'phone' => $phone,
                    'display_name' => $displayName,
                    'is_saved' => $isSaved,
                    'contact_model' => $contactModel ? $contactModel->toArray() : null,
                    'is_blocked' => $contactModel ? (bool)$contactModel->is_blocked : false,
                    'initial' => $initial,
                    'color' => $color,
                    'category' => $category,
                    'last_time' => $log->created_at ? $log->created_at->format('h:i A') : 'Recently',
                    'last_message' => $this->cleanSnippetText($this->extractMessageContent($log)),
                    'status' => $log->status,
                    'source_domain' => $log->source_domain,
                    'is_archived' => ($lastActivityTs < $archiveCutoff),
                    'messages' => [],
                    'unread_count' => 0,
                    'last_incoming_at' => null
                ];
            }

            if (empty($conversations[$phone]['source_domain']) && !empty($log->source_domain)) {
                $conversations[$phone]['source_domain'] = $log->source_domain;
            }

            $messageText = $this->extractMessageContent($log);
            $apiSender = is_array($log->api_response) ? ($log->api_response['sender'] ?? null) : null;
            $isOutgoing = (
                $apiSender === 'outgoing'
                || $log->template_name === 'live_chat_reply'
                || $log->template_name === 'auto_reply'
                || $log->status === 'success'
                || $log->status === 'failed'
                || str_starts_with($log->template_name ?? '', 'stm_')
                || str_starts_with($log->template_name ?? '', 'live_')
                || $log->template_name === '3p_direct_integration_test_template'
            );

            if (!$isOutgoing && $log->status !== 'read') {
                $conversations[$phone]['unread_count']++;
            }

            if (!$isOutgoing && $conversations[$phone]['last_incoming_at'] === null) {
                $conversations[$phone]['last_incoming_at'] = $log->created_at ? $log->created_at->format('Y-m-d H:i:s') : null;
            }

            $conversations[$phone]['messages'][] = [
                'id' => $log->id,
                'sender' => $isOutgoing ? 'outgoing' : 'incoming',
                'text' => $messageText,
                'status' => $log->status,
                'time' => $log->created_at ? $log->created_at->format('h:i A') : 'Just now',
                'created_at' => $log->created_at ? $log->created_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s')
            ];
        }

        // Add any remaining contacts that don't have WhatsApp logs yet
        foreach ($contacts as $phone => $contactModel) {
            $cleanPhone = ltrim($phone, '+');
            if (!isset($conversations[$cleanPhone])) {
                if ($contactModel->name && (!$contactModel->is_manually_saved && str_starts_with($contactModel->name, 'Contact '))) {
                    $displayName = '+' . $cleanPhone;
                    $isSaved = false;
                } else {
                    $displayName = $contactModel->name ?: '+' . $cleanPhone;
                    $isSaved = $contactModel->is_manually_saved;
                }
                $initial = strtoupper(substr($displayName, 0, 1));
                if (!preg_match('/[A-Za-z0-9]/', $initial)) {
                    $initial = 'C';
                }
                $color = $avatarColors[$colorIndex % count($avatarColors)];
                $colorIndex++;
                
                $contactTs = $contactModel->created_at ? $contactModel->created_at->timestamp : now()->timestamp;

                $conversations[$cleanPhone] = [
                    'phone' => $cleanPhone,
                    'display_name' => $displayName,
                    'is_saved' => $isSaved,
                    'contact_model' => $contactModel->toArray(),
                    'is_blocked' => (bool)$contactModel->is_blocked,
                    'initial' => $initial,
                    'color' => $color,
                    'category' => 'active', // default for UI
                    'last_time' => $contactModel->created_at ? $contactModel->created_at->format('h:i A') : '',
                    'last_message' => 'Click to start conversation',
                    'status' => '',
                    'source_domain' => null,
                    'is_archived' => ($contactTs < $archiveCutoff),
                    'messages' => [],
                    'unread_count' => 0,
                    'last_incoming_at' => null
                ];
            }
        }

        // Compute exact category counts
        foreach ($conversations as $phone => &$conv) {
            $conv['messages'] = array_reverse($conv['messages']);
            if (!empty($conv['is_archived'])) {
                $archivedCount++;
                continue;
            }
            if ($conv['category'] === 'intervened') {
                $intervenedCount++;
            } elseif ($conv['category'] === 'requesting') {
                $requestingCount++;
            } else {
                $activeCount++;
            }
        }

        // Top horizontal avatars (latest 10 active non-archived conversations)
        $activeConversations = array_filter($conversations, fn($c) => empty($c['is_archived']));
        $topAvatars = array_slice($activeConversations, 0, 10, true);

        return [
            'conversations'   => $conversations,
            'topAvatars'      => $topAvatars,
            'orderedPhones'   => array_keys($conversations),
            'activeCount'     => $activeCount,
            'requestingCount' => $requestingCount,
            'intervenedCount' => $intervenedCount,
            'archivedCount'   => $archivedCount,
        ];
    }

    /**
     * Display the Live Chat interface
     */
    public function index()
    {
        $data = $this->buildConversationsData();
        
        $user = Auth::user();
        $contactsQuery = \App\Models\Contact::orderBy('name', 'asc');
        
        if (!$user->isSuperAdmin()) {
            if ($user->isAdmin()) {
                $clientIds = \App\Models\User::where('created_by', $user->id)->pluck('id')->toArray();
                $userIds = array_merge([$user->id], $clientIds);
                $contactsQuery->whereIn('user_id', $userIds);
            } else {
                $contactsQuery->where('user_id', $user->id);
            }
        }
        
        $data['allContacts'] = $contactsQuery->get();

        // Fetch live Meta templates with image attachments for Live Chat template sender
        $metaTemplates = $this->whatsAppService->getMetaTemplates();
        if (\Illuminate\Support\Facades\Schema::hasTable('user_templates')) {
            $userTemplates = \App\Models\UserTemplate::all()->keyBy('template_name');
            foreach ($metaTemplates as &$tpl) {
                if (isset($userTemplates[$tpl['name']])) {
                    $compData = json_decode($userTemplates[$tpl['name']]->components, true);
                    if (!empty($compData['local_image_path'])) {
                        $tpl['local_image_url'] = '/storage/' . ltrim($compData['local_image_path'], '/');
                    }
                }
            }
        }
        $data['metaTemplates'] = $metaTemplates;

        return view('live-chat', $data);
    }

    /**
     * API to fetch fresh live chat data dynamically for auto-polling
     */
    public function fetchData()
    {
        $data = $this->buildConversationsData();
        return response()->json($data);
    }

    /**
     * Send a Live WhatsApp Message Reply & store in Database
     */
    public function sendReply(Request $request)
    {
        $messageText = trim($request->input('message_text', $request->input('text', $request->input('message', ''))));
        $rawPhone = trim($request->input('phone_number', $request->input('phone', '')));

        $mediaFiles = $request->file('media_files', []);
        if (!is_array($mediaFiles)) {
            $mediaFiles = $mediaFiles ? [$mediaFiles] : [];
        }

        // Fallback for single file input if any
        if ($request->hasFile('media_file') && count($mediaFiles) === 0) {
            $mediaFiles[] = $request->file('media_file');
        }

        $type = $request->input('type');
        $contactName = $request->input('contact_name');
        $contactPhone = $request->input('contact_phone');
        $templateName = $request->input('template_name');

        if (empty($messageText) && count($mediaFiles) === 0 && $type !== 'contact' && $type !== 'sticker' && empty($templateName)) {
            return response()->json([
                'success' => false,
                'message' => 'Please type a message text, attach a file, or select a template before sending.'
            ], 200);
        }

        // If phone_number is empty, fallback to latest contact phone from database
        if (empty($rawPhone)) {
            $latestLog = WhatsAppLog::latest()->first();
            $rawPhone = $latestLog ? $latestLog->phone_number : '';
        }

        $phoneNumber = preg_replace('/[^0-9]/', '', $rawPhone);

        if (strlen($phoneNumber) === 10) {
            $phoneNumber = '91' . $phoneNumber;
        }

        $templateName = $request->input('template_name');
        $latestProjectLog = WhatsAppLog::where('phone_number', $phoneNumber)
            ->whereNotNull('project_id')
            ->latest()
            ->first(['project_id', 'source_domain']);
        $replyProjectId = $latestProjectLog?->project_id;
        $replySourceDomain = $latestProjectLog?->source_domain;
        
        $returnedMessages = [];
        $hasError = false;
        $lastErrorMessage = 'Failed to send message.';

        // --- 1. SEND TEMPLATE (if selected) ---
        if (!empty($templateName) && $templateName !== 'custom_chat' && $templateName !== 'live_chat_reply') {
            $hasMediaHeader = false;
            $mediaId = null;
            $localImageUrl = null;
            $templateText = '';

            // Check if template has an image header in user_templates
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('user_templates')) {
                    $userTemplate = \App\Models\UserTemplate::where('template_name', $templateName)->first();
                    if ($userTemplate) {
                        $componentsData = json_decode($userTemplate->components, true);
                        if (!empty($componentsData['local_image_path'])) {
                            $filePath = storage_path('app/public/' . $componentsData['local_image_path']);
                            if (file_exists($filePath)) {
                                $detectedMime = mime_content_type($filePath) ?: 'image/jpeg';
                                $uploadedMediaId = $this->whatsAppService->uploadMedia($filePath, $detectedMime);
                                if ($uploadedMediaId) {
                                    $mediaId = $uploadedMediaId;
                                    $localImageUrl = '/storage/' . ltrim($componentsData['local_image_path'], '/');
                                    $hasMediaHeader = true;
                                }
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                \Log::error('LiveChat send template image upload error: ' . $e->getMessage());
            }

            // Build preview text from meta templates
            try {
                $metaTemplates = $this->whatsAppService->getMetaTemplates();
                foreach ($metaTemplates as $tpl) {
                    if (($tpl['name'] ?? '') === $templateName) {
                        $headerPart = '';
                        $bodyPart = '';
                        $footerPart = '';
                        foreach (($tpl['components'] ?? []) as $comp) {
                            $cType = strtoupper($comp['type'] ?? '');
                            if ($cType === 'HEADER' && in_array(strtoupper($comp['format'] ?? ''), ['IMAGE', 'VIDEO', 'DOCUMENT'])) {
                                $hasMediaHeader = true;
                            }
                            if ($cType === 'HEADER' && !empty($comp['text'])) {
                                $headerPart = '[HEADER]' . $comp['text'] . '[/HEADER] ';
                            }
                            if ($cType === 'BODY' && !empty($comp['text'])) {
                                $bodyPart = $comp['text'];
                            }
                            if ($cType === 'FOOTER' && !empty($comp['text'])) {
                                $footerPart = ' [FOOTER]' . $comp['text'] . '[/FOOTER]';
                            }
                        }
                        if (!empty($bodyPart)) {
                            $templateText = $headerPart . $bodyPart . $footerPart;
                        }
                        break;
                    }
                }
            } catch (\Exception $e) {}

            if (empty($templateText)) {
                $templateText = 'Campaign template message sent (' . $templateName . ')';
            }

            if ($templateName === '3p_direct_integration_test_template') {
                $apiResult = $this->whatsAppService->sendDirectIntegrationTemplate($phoneNumber);
            } elseif ($hasMediaHeader) {
                // Parse any variables from message_text if provided
                $bodyVariables = [];
                if (!empty($messageText)) {
                    $bodyVariables = array_map('trim', explode(',', $messageText));
                }
                $apiResult = $this->whatsAppService->sendMarketingTemplate($phoneNumber, $templateName, 'en_US', $bodyVariables, $mediaId);
            } else {
                $apiResult = $this->whatsAppService->sendTicketTemplate($phoneNumber, $templateName, 'en_US', '');
            }

            $status = ($apiResult['success'] ?? false) ? 'success' : 'failed';
            $apiResponse = $apiResult['response'] ?? [];
            if ($status === 'failed') {
                $hasError = true;
                $lastErrorMessage = $apiResult['response']['error']['message'] ?? 'Failed to send template.';
            }

            // Replace template placeholders if any
            $recipientName = '';
            try {
                $cleanPhone = preg_replace('/\D+/', '', $phoneNumber);
                $contact = \App\Models\Contact::where('phone', $phoneNumber)
                    ->orWhere('phone', $cleanPhone)
                    ->orWhere('phone', '+' . $cleanPhone)
                    ->first();
                if ($contact && !empty($contact->name) && !str_starts_with($contact->name, 'Contact ') && !str_starts_with($contact->name, '+')) {
                    $recipientName = $contact->name;
                }
            } catch (\Exception $e) {}

            if (!empty($bodyVariables[0])) {
                $templateText = str_replace(['{{1}}', '{1}'], $bodyVariables[0], $templateText);
            } elseif (!empty($recipientName)) {
                $templateText = str_replace(['{{1}}', '{1}'], $recipientName, $templateText);
            } else {
                $templateText = preg_replace('/\{\{1\}\}\s*/u', '', $templateText);
                $templateText = str_replace('{1}', '', $templateText);
            }
            if (!empty($bodyVariables[1])) {
                $templateText = str_replace(['{{2}}', '{2}'], $bodyVariables[1], $templateText);
            } else {
                $templateText = str_replace(['{{2}}', '{2}'], 'विशेष पूजा सेवा', $templateText);
            }
            $templateText = preg_replace('/\{\{\d+\}\}/', '', $templateText);

            $sentTextWithMedia = $templateText;
            if ($localImageUrl) {
                $sentTextWithMedia = "[Media Attachment: {$localImageUrl}]\n" . $sentTextWithMedia;
            }
            $apiResponse['sent_text'] = $sentTextWithMedia;

            $log = WhatsAppLog::create([
                'user_id'       => Auth::id(),
                'phone_number'  => $phoneNumber,
                'template_name' => $templateName,
                'message_type'  => 'template',
                'status'        => $status,
                'api_response'  => $apiResponse,
            ]);

            $returnedMessages[] = [
                'id' => $log->id,
                'phone_number' => $phoneNumber,
                'text' => $this->extractMessageContent($log),
                'sender' => 'outgoing',
                'status' => $status,
                'time' => $log->created_at ? $log->created_at->format('h:i A') : 'Just now',
                'created_at' => $log->created_at ? $log->created_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s')
            ];
        }

        // --- 2. MULTIPLE MEDIA FILES LOGIC ---
        if (count($mediaFiles) > 0) {
            if (!file_exists(public_path('whatsapp_media'))) {
                @mkdir(public_path('whatsapp_media'), 0755, true);
            }

            foreach ($mediaFiles as $index => $mediaFile) {
                if (!$mediaFile->isValid()) {
                    $hasError = true;
                    $lastErrorMessage = 'File upload failed: ' . $mediaFile->getErrorMessage();
                    continue;
                }

                $mediaId = null;
                $mediaType = null;
                $mediaUrlText = "";

                $extension = strtolower($mediaFile->getClientOriginalExtension());
                $mimeType = $mediaFile->getMimeType() ?: 'application/octet-stream';

                if (in_array($extension, ['cdr', 'pmd', 'psd'])) {
                    $mimeType = 'application/pdf';
                }

                if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif', 'bmp']) || (str_starts_with($mimeType, 'image/') && !in_array($extension, ['cdr', 'pmd', 'psd']))) {
                    $mediaType = 'image';
                    if ($extension === 'jfif') {
                        $mimeType = 'image/jpeg';
                    }
                } elseif (in_array($extension, ['mp4', '3gp', '3gpp', 'mov', 'webm', 'm4v', 'avi', 'mkv']) || str_starts_with($mimeType, 'video/')) {
                    $mediaType = 'video';
                    if (in_array($extension, ['3gp', '3gpp'])) {
                        $mimeType = 'video/3gpp';
                    } elseif ($extension === 'mp4' || $extension === 'm4v') {
                        $mimeType = 'video/mp4';
                    }

                    if ($mediaFile->getSize() > 16 * 1024 * 1024) {
                        $hasError = true;
                        $lastErrorMessage = 'Video size exceeds WhatsApp 16 MB limit.';
                        continue;
                    }

                    if (!in_array($extension, ['mp4', '3gp', '3gpp', 'm4v'])) {
                        $hasError = true;
                        $lastErrorMessage = 'WhatsApp supports only MP4 or 3GP video files.';
                        continue;
                    }
                } else {
                    $mediaType = 'document';
                }

                $mediaId = $this->whatsAppService->uploadMedia($mediaFile, $mimeType);

                if (!$mediaId) {
                    $hasError = true;
                    $lastErrorMessage = $this->whatsAppService->lastMediaUploadError
                        ? ('Video/Media upload failed: ' . $this->whatsAppService->lastMediaUploadError)
                        : 'Failed to upload media to WhatsApp Meta API.';
                    continue;
                }

                $safeName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $mediaFile->getClientOriginalName());
                $finalName = time() . '_' . $index . '_' . $safeName;
                $mediaFile->move(public_path('whatsapp_media'), $finalName);

                $mediaUrl = '/whatsapp_media/' . $finalName;
                $mediaUrlText = "\n[Media Attachment: " . $mediaUrl . "]";

                // First file gets the caption text, the rest get empty string
                $textForThisMessage = ($index === 0) ? $messageText : "";

                $apiResult = $this->whatsAppService->sendCustomMessage($phoneNumber, $textForThisMessage, $mediaId, $mediaType, null, null, $mediaFile->getClientOriginalName());
                
                $status = ($apiResult['success'] ?? false) ? 'success' : 'failed';
                $apiResponse = $apiResult['response'] ?? [];
                
                if ($status === 'failed') {
                    $hasError = true;
                    $lastErrorMessage = $apiResult['response']['error']['message'] ?? 'Failed to send media via Meta API.';
                }

                $apiResponse['sent_text'] = trim($textForThisMessage . $mediaUrlText);

                $log = WhatsAppLog::create([
                    'user_id'       => Auth::id(),
                    'project_id'    => $replyProjectId,
                    'source_domain' => $replySourceDomain,
                    'phone_number'  => $phoneNumber,
                    'template_name' => 'live_chat_reply',
                    'message_type'  => $mediaType ?? 'text',
                    'status'        => $status,
                    'api_response'  => $apiResponse,
                ]);

                $returnedMessages[] = [
                    'id' => $log->id,
                    'phone_number' => $phoneNumber,
                    'text' => $this->extractMessageContent($log),
                    'sender' => 'outgoing',
                    'status' => $status,
                    'time' => $log->created_at ? $log->created_at->format('h:i A') : 'Just now',
                    'created_at' => $log->created_at ? $log->created_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s')
                ];
            }
        } 
        // --- 3. TEXT / CONTACT / STICKER MESSAGE LOGIC ---
        elseif (!empty($messageText) || $type === 'contact' || $type === 'sticker') {
            if ($type === 'contact' && $contactName && $contactPhone) {
                $apiResult = $this->whatsAppService->sendContact($phoneNumber, $contactName, $contactPhone);
                $messageText = "📱 *Contact Card*\n*Name:* {$contactName}\n*Phone:* +{$contactPhone}";
            } elseif ($type === 'sticker' && $request->input('sticker_url')) {
                // Download sticker, upload to Meta, and send as sticker
                $stickerUrl = $request->input('sticker_url');
                $tempPath = sys_get_temp_dir() . '/' . uniqid('sticker_') . '.webp';
                file_put_contents($tempPath, file_get_contents($stickerUrl));
                
                $uploadedFile = new \Illuminate\Http\UploadedFile($tempPath, 'sticker.webp', 'image/webp', null, true);
                $mediaId = $this->whatsAppService->uploadMedia($uploadedFile, 'image/webp');
                
                $apiResult = $this->whatsAppService->sendCustomMessage($phoneNumber, "", $mediaId, 'sticker');
                
                $finalName = time() . '_sticker.webp';
                
                if (!file_exists(public_path('whatsapp_media'))) {
                    @mkdir(public_path('whatsapp_media'), 0755, true);
                }
                copy($tempPath, public_path('whatsapp_media/' . $finalName));
                $mediaUrl = '/whatsapp_media/' . $finalName;
                
                $messageText = "\n[Media Attachment: " . $mediaUrl . "]";
                @unlink($tempPath);
            } else {
                $apiResult = $this->whatsAppService->sendCustomMessage($phoneNumber, $messageText, null, null);
            }

            $status = ($apiResult['success'] ?? false) ? 'success' : 'failed';
            $apiResponse = $apiResult['response'] ?? [];
            
            if ($status === 'failed') {
                $hasError = true;
                $lastErrorMessage = $apiResult['response']['error']['message'] ?? 'Failed to send text message.';
            }

            $apiResponse['sent_text'] = trim($messageText);

            $log = WhatsAppLog::create([
                'user_id'       => Auth::id(),
                'project_id'    => $replyProjectId,
                'source_domain' => $replySourceDomain,
                'phone_number'  => $phoneNumber,
                'template_name' => 'live_chat_reply',
                'message_type'  => 'text',
                'status'        => $status,
                'api_response'  => $apiResponse,
            ]);

            $returnedMessages[] = [
                'id' => $log->id,
                'phone_number' => $phoneNumber,
                'text' => $this->extractMessageContent($log),
                'sender' => 'outgoing',
                'status' => $status,
                'time' => $log->created_at ? $log->created_at->format('h:i A') : 'Just now',
                'created_at' => $log->created_at ? $log->created_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s')
            ];
        }

        // Auto-register contact if missing
        if (Auth::check()) {
            try {
                Contact::firstOrCreate(
                    ['user_id' => Auth::id(), 'phone' => $phoneNumber],
                    ['name' => null, 'status' => 'active']
                );
            } catch (\Exception $e) {}
        }

        if ($hasError && (empty($returnedMessages) || (count($returnedMessages) === 1 && $returnedMessages[0]['status'] === 'failed'))) {
            return response()->json([
                'success' => false,
                'message' => $lastErrorMessage,
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Message(s) processed successfully!',
            'data' => $returnedMessages
        ], 200);
    }

    /**
     * Forward a message to one or multiple contacts
     */
    public function forwardMessage(Request $request)
    {
        $phones = $request->input('phones', []);
        $messageId = $request->input('message_id');
        
        $log = WhatsAppLog::find($messageId);
        if (!$log) return response()->json(['success' => false, 'message' => 'Message not found']);
        
        $text = $this->extractMessageContent($log);
        
        $mediaUrl = null;
        if (preg_match('/\[Media Attachment:\s*([^\s\]]+)\]/i', $text, $matches)) {
            $mediaUrl = $matches[1];
            $text = trim(str_replace($matches[0], '', $text));
        }
        
        $hasError = false;
        
        foreach ($phones as $phone) {
            if (empty($phone)) continue;
            
            $mediaId = null;
            $mediaType = null;
            
            if ($mediaUrl) {
                // Determine type
                $ext = strtolower(pathinfo($mediaUrl, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg','jpeg','png','webp','jfif','bmp','gif'])) $mediaType = 'image';
                elseif (in_array($ext, ['mp4'])) $mediaType = 'video';
                else $mediaType = 'document';
                
                // Resolve local path
                $localPath = null;
                if (str_starts_with($mediaUrl, '/public/')) {
                    $localPath = base_path(ltrim($mediaUrl, '/'));
                } else {
                    $localPath = public_path(ltrim($mediaUrl, '/'));
                }
                
                if (file_exists($localPath)) {
                    $mimeType = mime_content_type($localPath);
                    $uploadedFile = new \Illuminate\Http\UploadedFile($localPath, basename($localPath), $mimeType, null, true);
                    $mediaId = $this->whatsAppService->uploadMedia($uploadedFile, $mimeType);
                } else {
                    // Try downloading if it's external url
                    try {
                        $tempPath = sys_get_temp_dir() . '/' . uniqid() . '.' . $ext;
                        file_put_contents($tempPath, file_get_contents($mediaUrl));
                        $mimeType = mime_content_type($tempPath);
                        $uploadedFile = new \Illuminate\Http\UploadedFile($tempPath, basename($mediaUrl), $mimeType, null, true);
                        $mediaId = $this->whatsAppService->uploadMedia($uploadedFile, $mimeType);
                        @unlink($tempPath);
                    } catch (\Exception $e) {}
                }
            }
            
            $apiResult = $this->whatsAppService->sendCustomMessage($phone, $text, $mediaId, $mediaType);
            $status = ($apiResult['success'] ?? false) ? 'success' : 'failed';
            $apiResponse = $apiResult['response'] ?? [];
            $apiResponse['sent_text'] = trim($text . ($mediaUrl ? "\n[Media Attachment: $mediaUrl]" : ""));
            
            WhatsAppLog::create([
                'user_id' => Auth::id(),
                'phone_number' => $phone,
                'template_name' => 'live_chat_reply',
                'message_type' => 'text',
                'status' => $status,
                'api_response' => $apiResponse,
            ]);
            
            if ($status === 'failed') {
                $hasError = true;
            }
        }
        
        return response()->json([
            'success' => true,
            'message' => $hasError ? 'Message forwarded with some errors.' : 'Message forwarded successfully!'
        ]);
    }

    /**
     * Cache for user template image paths to avoid repeated DB queries
     */
    protected static $userTemplatesCache = null;

    protected function getUserTemplateImagePath($templateName)
    {
        if (empty($templateName)) return null;

        if (self::$userTemplatesCache === null) {
            self::$userTemplatesCache = [];
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('user_templates')) {
                    $templates = \App\Models\UserTemplate::all();
                    foreach ($templates as $t) {
                        $comp = json_decode($t->components, true);
                        if (!empty($comp['local_image_path'])) {
                            self::$userTemplatesCache[$t->template_name] = $comp['local_image_path'];
                        }
                    }
                }
            } catch (\Exception $e) {}
        }

        return self::$userTemplatesCache[$templateName] ?? null;
    }

    /**
     * Normalize media URLs safely without breaking /public/ on shared hosting
     */
    protected function normalizeMediaUrl($url)
    {
        if (empty($url)) return $url;

        $clean = trim($url);
        if (!str_starts_with($clean, 'http://') && !str_starts_with($clean, 'https://') && !str_starts_with($clean, '/')) {
            $clean = '/' . $clean;
        }

        return $clean;
    }

    /**
     * Find local media URL for a given filename
     */
    protected function findLocalMediaUrl($fileName)
    {
        if (empty($fileName)) return null;

        if (file_exists(public_path('whatsapp_media/' . $fileName))) {
            return '/whatsapp_media/' . $fileName;
        }
        if (file_exists(storage_path('app/public/' . $fileName))) {
            return '/storage/' . $fileName;
        }
        if (file_exists(storage_path('app/public/template_images/' . $fileName))) {
            return '/storage/template_images/' . $fileName;
        }
        if (file_exists(public_path('images/' . $fileName))) {
            return '/images/' . $fileName;
        }

        return null;
    }

    /**
     * Helper to extract human readable text from WhatsAppLog
     */
    private function extractMessageContent($log)
    {
        $text = '';
        if (is_array($log->api_response)) {
            if (isset($log->api_response['sent_text'])) {
                $text = $log->api_response['sent_text'];
            } elseif (isset($log->api_response['text'])) {
                $text = $log->api_response['text'];
            } elseif (isset($log->api_response['messages'][0]['id'])) {
                $text = 'Campaign template message sent (' . ($log->template_name ?? 'Bulk WhatsApp') . ')';
            }
        }

        if (empty($text)) {
            $text = $log->template_name ? ('Campaign: ' . $log->template_name) : 'Message';
        }

        // 1. If text already has a [Media Attachment: ...], normalize its URL
        if (preg_match('/\[Media Attachment:\s*([^\s\]]+)\]/i', $text, $matches)) {
            $normalizedUrl = $this->normalizeMediaUrl($matches[1]);
            $text = str_replace($matches[0], "[Media Attachment: {$normalizedUrl}]", $text);
        }

        // 2. Check if this is a template message with a header image in user_templates
        if (!str_contains($text, '[Media Attachment:') && !empty($log->template_name) && $log->template_name !== 'custom_campaign' && $log->template_name !== 'live_chat_reply') {
            $imagePath = $this->getUserTemplateImagePath($log->template_name);
            if ($imagePath) {
                $imageUrl = '/storage/' . ltrim($imagePath, '/');
                $text = "[Media Attachment: {$imageUrl}]\n" . $text;
            }
        }

        // 3. Replace dynamic template placeholders like {{1}}, {{2}} with actual recipient/service values
        if (str_contains($text, '{{') || str_contains($text, '{1}')) {
            $recipientName = '';
            try {
                $cleanPhone = preg_replace('/\D+/', '', $log->phone_number ?? '');
                $contact = \App\Models\Contact::where('phone', $log->phone_number)
                    ->orWhere('phone', $cleanPhone)
                    ->orWhere('phone', '+' . $cleanPhone)
                    ->first();
                if ($contact && !empty($contact->name) && !str_starts_with($contact->name, 'Contact ') && !str_starts_with($contact->name, '+')) {
                    $recipientName = $contact->name;
                }
            } catch (\Exception $e) {}

            if (!empty($recipientName)) {
                $text = str_replace(['{{1}}', '{1}'], $recipientName, $text);
            } else {
                $text = preg_replace('/\{\{1\}\}\s*/u', '', $text);
                $text = str_replace('{1}', '', $text);
            }
            $text = str_replace(['{{2}}', '{2}'], 'विशेष पूजा सेवा', $text);
            $text = preg_replace('/\{\{\d+\}\}/', '', $text);
        }

        // 4. Check if message_type is image / document / media and file_name exists
        if (is_array($log->api_response) && !empty($log->api_response['file_name']) && !str_contains($text, '[Media Attachment:')) {
            $fileName = $log->api_response['file_name'];
            $mediaUrl = $this->findLocalMediaUrl($fileName);
            if ($mediaUrl) {
                $caption = (!empty($text) && !str_starts_with($text, 'Campaign template')) ? ("\n" . $text) : '';
                $text = "[Media Attachment: {$mediaUrl}]" . $caption;
            }
        }

        return $text;
    }

    /**
     * Clean template tags from text for the sidebar snippet preview
     */
    private function cleanSnippetText($text)
    {
        // Replace media tags with friendly icon in snippet
        $text = preg_replace('/\[Media Attachment:\s*([^\s\]]+)\]/i', '📷 Media: ', $text);
        // Keep header text followed by dash
        $text = preg_replace('/\[HEADER\](.*?)\[\/HEADER\]/s', '$1 - ', $text);
        // Remove footer completely from snippet
        $text = preg_replace('/\[FOOTER\](.*?)\[\/FOOTER\]/s', '', $text);
        
        $text = str_replace("\n", " ", $text);
        return trim($text);
    }

    /**
     * Delete an entire conversation (all logs for a specific phone number).
     */
    public function destroyChat($phone)
    {
        try {
            $user = Auth::user();
            $userIds = [];
            
            if (!$user->isSuperAdmin()) {
                if ($user->isAdmin()) {
                    $clientIds = \App\Models\User::where('created_by', $user->id)->pluck('id')->toArray();
                    $userIds = array_merge([$user->id], $clientIds);
                } else {
                    $userIds = [$user->id];
                }
            }
            
            $query = WhatsAppLog::where('phone_number', $phone)->where(function ($q) {
            $q->whereNull('message_type')
              ->orWhere('message_type', '!=', 'authentication_otp');
        });
            
            if (!$user->isSuperAdmin()) {
                $allowedPhones = \App\Models\Contact::whereIn('user_id', $userIds)->pluck('phone')->toArray();
                $query->where(function($q) use ($userIds, $allowedPhones) {
                    $q->whereIn('user_id', $userIds)
                      ->orWhere(function($subQ) use ($allowedPhones) {
                          $subQ->whereNull('user_id');
                          if (!empty($allowedPhones)) {
                              $subQ->whereIn('phone_number', $allowedPhones);
                          } else {
                              $subQ->whereRaw('1 = 0');
                          }
                      });
                });
            }
            
            $query->delete();

            return response()->json([
                'success' => true,
                'message' => 'Chat deleted successfully.'
            ]);
        } catch (\Exception $e) {
            Log::error('Error deleting chat: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete chat.'
            ], 500);
        }
    }

    /**
     * Mark all incoming messages for a phone number as read.
     */
    public function markRead($phone)
    {
        try {
            $user = Auth::user();
            $userIds = [];
            
            if (!$user->isSuperAdmin()) {
                if ($user->isAdmin()) {
                    $clientIds = \App\Models\User::where('created_by', $user->id)->pluck('id')->toArray();
                    $userIds = array_merge([$user->id], $clientIds);
                } else {
                    $userIds = [$user->id];
                }
            }

            $query = WhatsAppLog::where('phone_number', $phone)->where('status', 'received');
            
            if (!$user->isSuperAdmin()) {
                $allowedPhones = \App\Models\Contact::whereIn('user_id', $userIds)->pluck('phone')->toArray();
                $query->where(function($q) use ($userIds, $allowedPhones) {
                    $q->whereIn('user_id', $userIds)
                      ->orWhere(function($subQ) use ($allowedPhones) {
                          $subQ->whereNull('user_id');
                          if (!empty($allowedPhones)) {
                              $subQ->whereIn('phone_number', $allowedPhones);
                          } else {
                              $subQ->whereRaw('1 = 0');
                          }
                      });
                });
            }
            
            $query->update(['status' => 'read']);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Mark the latest message for a phone number as unread.
     */
    public function markUnread($phone)
    {
        try {
            $user = Auth::user();
            $userIds = [];
            
            if (!$user->isSuperAdmin()) {
                if ($user->isAdmin()) {
                    $clientIds = \App\Models\User::where('created_by', $user->id)->pluck('id')->toArray();
                    $userIds = array_merge([$user->id], $clientIds);
                } else {
                    $userIds = [$user->id];
                }
            }

            // Find the latest batch of "read" incoming messages
            $query = WhatsAppLog::where('phone_number', $phone)
                ->whereNull('template_name')
                ->where('status', 'read');
                
            if (!$user->isSuperAdmin()) {
                $allowedPhones = \App\Models\Contact::whereIn('user_id', $userIds)->pluck('phone')->toArray();
                $query->where(function($q) use ($userIds, $allowedPhones) {
                    $q->whereIn('user_id', $userIds)
                      ->orWhere(function($subQ) use ($allowedPhones) {
                          $subQ->whereNull('user_id');
                          if (!empty($allowedPhones)) {
                              $subQ->whereIn('phone_number', $allowedPhones);
                          } else {
                              $subQ->whereRaw('1 = 0');
                          }
                      });
                });
            }

            $latestReadMsg = $query->orderBy('updated_at', 'desc')->first();

            if ($latestReadMsg) {
                $timeWindowStart = $latestReadMsg->updated_at->copy()->subSeconds(2);
                $timeWindowEnd = $latestReadMsg->updated_at->copy()->addSeconds(2);
                
                $updateQuery = WhatsAppLog::where('phone_number', $phone)
                    ->whereNull('template_name')
                    ->where('status', 'read')
                    ->whereBetween('updated_at', [$timeWindowStart, $timeWindowEnd]);
                    
                if (!$user->isSuperAdmin()) {
                    $updateQuery->where(function($q) use ($userIds, $allowedPhones) {
                        $q->whereIn('user_id', $userIds)
                          ->orWhere(function($subQ) use ($allowedPhones) {
                              $subQ->whereNull('user_id');
                              if (!empty($allowedPhones)) {
                                  $subQ->whereIn('phone_number', $allowedPhones);
                              } else {
                                  $subQ->whereRaw('1 = 0');
                              }
                          });
                    });
                }
                
                $affected = $updateQuery->update(['status' => 'received']);
                \Log::info("Mark Unread updated {$affected} messages for {$phone}");
            }

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Delete a specific message locally (and attempt Meta API if supported).
     */
    public function destroyMessage($id)
    {
        try {
            $log = WhatsAppLog::findOrFail($id);
            $log->delete();
            return response()->json(['success' => true, 'message' => 'Message deleted successfully']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete message: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Update a specific message text locally.
     */
    public function updateMessage(Request $request, $id)
    {
        try {
            $log = WhatsAppLog::findOrFail($id);
            
            // Send the updated text as a new message to the user via WhatsApp API
            $apiResult = $this->whatsAppService->sendCustomMessage($log->phone_number, $request->text, null, null);
            
            if (!isset($apiResult['success']) || !$apiResult['success']) {
                $errorMsg = $apiResult['response']['error']['message'] ?? 'Failed to send updated message via Meta API.';
                return response()->json(['success' => false, 'message' => $errorMsg], 500);
            }

            $apiResponse = is_array($log->api_response) ? $log->api_response : (json_decode($log->api_response, true) ?? []);
            $apiResponse['sent_text'] = $request->text;
            
            $log->api_response = $apiResponse;
            $log->save();

            return response()->json(['success' => true, 'message' => 'Message updated successfully']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to update message: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Toggle Block/Unblock status for a contact.
     */
    public function toggleBlock($phone)
    {
        try {
            $contact = Contact::firstOrCreate(['phone' => $phone]);
            $contact->is_blocked = !$contact->is_blocked;
            $contact->save();

            return response()->json([
                'success' => true, 
                'is_blocked' => $contact->is_blocked,
                'message' => $contact->is_blocked ? 'Contact blocked' : 'Contact unblocked'
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Export chat history to a text file.
     */
    public function exportChat($phone)
    {
        $user = Auth::user();
        $userIds = [];
        
        if (!$user->isSuperAdmin()) {
            if ($user->isAdmin()) {
                $clientIds = \App\Models\User::where('created_by', $user->id)->pluck('id')->toArray();
                $userIds = array_merge([$user->id], $clientIds);
            } else {
                $userIds = [$user->id];
            }
        }

        $query = WhatsAppLog::where('phone_number', $phone)->where(function ($q) {
            $q->whereNull('message_type')
              ->orWhere('message_type', '!=', 'authentication_otp');
        });
        
        if (!$user->isSuperAdmin()) {
            $allowedPhones = \App\Models\Contact::whereIn('user_id', $userIds)->pluck('phone')->toArray();
            $query->where(function($q) use ($userIds, $allowedPhones) {
                $q->whereIn('user_id', $userIds)
                  ->orWhere(function($subQ) use ($allowedPhones) {
                      $subQ->whereNull('user_id');
                      if (!empty($allowedPhones)) {
                          $subQ->whereIn('phone_number', $allowedPhones);
                      } else {
                          $subQ->whereRaw('1 = 0');
                      }
                  });
            });
        }
        
        $logs = $query->orderBy('created_at', 'asc')->get();

        $contact = \App\Models\Contact::where('phone', $phone)->first();
        $customerName = $contact && $contact->name ? $contact->name : '+' . $phone;

        $content = "WhatsApp Chat History with {$customerName}\n";
        $content .= "Exported on: " . now()->format('Y-m-d H:i:s') . "\n";
        $content .= str_repeat("-", 50) . "\n\n";

        foreach ($logs as $log) {
            $date = $log->created_at ? $log->created_at->format('Y-m-d H:i:s') : 'Unknown Date';
            
            $businessName = 'Business';
            if ($log->user) {
                // Fetch the role if exists, otherwise fallback to name
                $businessName = $log->user->role ?? $log->user->name ?? 'Admin';
            }
            
            $sender = ($log->template_name === 'customer_incoming' || $log->status === 'received') ? $customerName : $businessName;
            $text = $this->extractMessageContent($log);
            
            // Clean up text
            $text = str_replace("\n", " ", $text);
            $content .= "[{$date}] {$sender}: {$text}\n";
        }

        $filename = "Chat_Export_{$phone}_" . date('Ymd_His') . ".txt";

        return response($content)
            ->header('Content-Type', 'text/plain')
            ->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
    }
}
