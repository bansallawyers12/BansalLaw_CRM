<?php

namespace App\Services\EmailSync;

use App\Http\Controllers\CRM\EmailUploadController;
use App\Logging\EmailOpsLogPruner;
use App\Logging\InboxSyncLogger;
use App\Models\Admin;
use App\Models\Email;
use App\Models\EmailLog;
use App\Models\EmailLogAttachment;
use App\Models\Staff;
use App\Services\EmailMatchingService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class IncomingEmailSyncService
{
    private const PARSER_DOWN_CACHE_KEY = 'inbox_sync_parser_unavailable';

    /** @var list<string>|null */
    private static ?array $syncableMailboxAddressesCache = null;

    /** @var list<int>|null */
    private static ?array $syncableMailboxIdsCache = null;

    private string $currentSyncSource = 'cron';

    public function __construct(
        private ZohoImapFetcher $imapFetcher,
        private EmailMatchingService $matchingService,
        private EmailUploadController $uploadController,
        private ImapSyncKnownMessageFilter $knownMessageFilter,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function syncAll(?string $mailboxFilter = null, ?\DateTimeInterface $since = null, string $syncSource = 'cron'): array
    {
        self::configureSyncRuntime();

        $this->currentSyncSource = in_array($syncSource, ['manual', 'cron', 'compose'], true) ? $syncSource : 'cron';

        if (! InboxSyncMasterControl::isEnabled()) {
            return [
                'success' => false,
                'message' => InboxSyncMasterControl::disabledMessage(),
                'mailboxes' => [],
            ];
        }

        $query = Email::query()
            ->where('status', true)
            ->where('sync_enabled', true);
        self::applyMailboxHasZohoPasswordScope($query);
        self::applyExcludedMailboxesScope($query);

        if ($mailboxFilter !== null && $mailboxFilter !== '') {
            $query->whereRaw('LOWER(email) = ?', [strtolower(trim($mailboxFilter))]);
        }

        $mailboxes = $query->orderBy('email')->get();

        if (! self::isPythonParserAvailable()) {
            self::markParserUnavailable();
        }

        $forceCatchup = self::isPythonParserAvailable() && self::consumeParserRecoveryFlag();

        $summary = [
            'success' => true,
            'mailboxes' => [],
            'total_imported' => 0,
            'total_skipped' => 0,
            'total_failed' => 0,
            'auto_catchup' => $forceCatchup,
        ];

        foreach ($mailboxes as $mailbox) {
            $summary['mailboxes'][$mailbox->email] = $this->syncMailbox($mailbox, $since, $forceCatchup);
            $summary['total_imported'] += (int) ($summary['mailboxes'][$mailbox->email]['imported'] ?? 0);
            $summary['total_skipped'] += (int) ($summary['mailboxes'][$mailbox->email]['skipped'] ?? 0);
            $summary['total_failed'] += (int) ($summary['mailboxes'][$mailbox->email]['failed'] ?? 0);
        }

        try {
            $summary['subject_auto_assigned'] = app(SubjectReferenceAutoAssignService::class)
                ->assignMatchingUnassignedEmails();
        } catch (Throwable $e) {
            InboxSyncLogger::warning('Subject-reference auto-assign after sync failed', [
                'error' => $e->getMessage(),
            ]);
            $summary['subject_auto_assigned'] = 0;
        }

        return InboxSyncSummaryPresenter::withPresentationAliases($summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function syncMailbox(Email $mailbox, ?\DateTimeInterface $since = null, bool $forceCatchup = false): array
    {
        if (self::isMailboxExcluded((string) ($mailbox->email ?? ''))) {
            return [
                'mailbox' => $mailbox->email,
                'imported' => 0,
                'skipped' => 0,
                'failed' => 0,
                'errors' => ['Mailbox excluded from Zoho inbox/sent sync'],
                'last_uid' => (int) ($mailbox->last_imap_uid ?? 0),
                'excluded' => true,
            ];
        }

        $staffUserId = $mailbox->resolveOwnerStaffId();
        if (! $staffUserId) {
            $error = 'No staff user linked to mailbox '.$mailbox->email;
            $this->markSyncError($mailbox, $error);

            return [
                'mailbox' => $mailbox->email,
                'imported' => 0,
                'skipped' => 0,
                'failed' => 0,
                'errors' => [$error],
                'last_uid' => (int) ($mailbox->last_imap_uid ?? 0),
            ];
        }

        $inboxAfterUid = $this->resolveImapCursor($mailbox, 'inbox');

        $inboxResult = $this->syncMailboxFolder(
            $mailbox,
            $staffUserId,
            (array) config('imap_sync.folders', ['INBOX']),
            $inboxAfterUid,
            'inbox',
            $since
        );

        $combined = $inboxResult;
        $mailbox->last_imap_uid = $inboxResult['last_uid'];
        $combined['last_uid'] = $inboxResult['last_uid'];

        if ($this->shouldSyncSentFolder($mailbox)) {
            $sentAfterUid = $this->resolveImapCursor($mailbox, 'sent');
            $sentResult = $this->syncMailboxFolder(
                $mailbox,
                $staffUserId,
                (array) config('imap_sync.sent_folders', ['Sent']),
                $sentAfterUid,
                'sent',
                $this->clampSentSyncSince($since)
            );

            $combined = $this->mergeSyncResults($combined, $sentResult);
            $combined['sent_last_uid'] = $sentResult['last_uid'];
            $mailbox->last_imap_uid_sent = $sentResult['last_uid'];
        }

        $combined = $this->runAutoCatchupIfNeeded($mailbox, $staffUserId, $combined, $forceCatchup);

        $mailbox->last_synced_at = now();
        $mailbox->last_sync_error = $combined['errors'] === [] ? null : Str::limit(implode('; ', $combined['errors']), 2000);
        $mailbox->save();

        return $combined;
    }

    /**
     * Whether this mailbox sync should also pull Zoho Sent.
     */
    protected function shouldSyncSentFolder(Email $mailbox): bool
    {
        if ((bool) config('imap_sync.always_sync_sent', true)) {
            return true;
        }

        return (bool) ($mailbox->sync_sent_enabled ?? false);
    }

    /**
     * Roll back IMAP UID watermarks that were advanced without a successful import.
     */
    protected function resolveImapCursor(Email $mailbox, string $folderType): int
    {
        $column = $folderType === 'sent' ? 'last_imap_uid_sent' : 'last_imap_uid';
        $stored = (int) ($mailbox->$column ?? 0);
        $mailBodyType = $folderType === 'sent' ? 'sent' : 'inbox';

        $importedMax = (int) (EmailLog::query()
            ->where('synced_email_id', $mailbox->id)
            ->where('mail_body_type', $mailBodyType)
            ->whereNotNull('imap_uid')
            ->max('imap_uid') ?? 0);

        // Watermark ahead of any imported mail (or no imports yet) means prior DESC/range
        // syncs jumped the cursor and left gaps — rewind so catch-up can refill.
        if ($stored > 0 && $stored > $importedMax) {
            InboxSyncLogger::warning('Healed IMAP UID watermark from imported mail history', [
                'mailbox' => $mailbox->email,
                'folder_type' => $folderType,
                'stored_uid' => $stored,
                'imported_max_uid' => $importedMax,
            ]);

            $mailbox->$column = $importedMax;

            return $importedMax;
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $primary
     */
    protected function runAutoCatchupIfNeeded(
        Email $mailbox,
        int $staffUserId,
        array $primary,
        bool $forceCatchup
    ): array {
        if (! config('imap_sync.auto_catchup_enabled', true)) {
            return $primary;
        }

        if (! self::isPythonParserAvailable()) {
            self::markParserUnavailable();

            return $primary;
        }

        $needsCatchup = $forceCatchup
            || $this->shouldRunPeriodicCatchup($mailbox)
            || $this->primarySyncHadImportFailures($primary);

        if (! $needsCatchup) {
            return $primary;
        }

        $days = max(1, (int) config('imap_sync.auto_catchup_days', 7));
        $timezone = (string) config('app.timezone', 'UTC');
        $catchupSince = now($timezone)->subDays($days - 1)->startOfDay();
        $availabilityFloor = self::resolveUnassignedAvailableFrom();
        if ($availabilityFloor !== null && $catchupSince->lt($availabilityFloor)) {
            $catchupSince = $availabilityFloor->copy();
        }

        $reason = $forceCatchup
            ? 'parser_recovery'
            : ($this->primarySyncHadImportFailures($primary) ? 'import_failures' : 'periodic');

        InboxSyncLogger::info('Automatic catch-up inbox sync started', [
            'mailbox' => $mailbox->email,
            'since' => $catchupSince->format('c'),
            'reason' => $reason,
        ]);

        $catchupInbox = $this->syncMailboxFolder(
            $mailbox,
            $staffUserId,
            (array) config('imap_sync.folders', ['INBOX']),
            (int) ($mailbox->last_imap_uid ?? 0),
            'inbox',
            $catchupSince
        );

        $combined = $this->mergeSyncResults($primary, $catchupInbox);
        $combined['auto_catchup'] = true;
        $combined['auto_catchup_reason'] = $reason;
        $mailbox->last_imap_uid = max((int) ($mailbox->last_imap_uid ?? 0), (int) ($catchupInbox['last_uid'] ?? 0));
        $combined['last_uid'] = $mailbox->last_imap_uid;

        $catchupSent = null;
        if ($this->shouldSyncSentFolder($mailbox)) {
            $catchupSent = $this->syncMailboxFolder(
                $mailbox,
                $staffUserId,
                (array) config('imap_sync.sent_folders', ['Sent']),
                (int) ($mailbox->last_imap_uid_sent ?? 0),
                'sent',
                $this->clampSentSyncSince($catchupSince)
            );

            $combined = $this->mergeSyncResults($combined, $catchupSent);
            $mailbox->last_imap_uid_sent = max(
                (int) ($mailbox->last_imap_uid_sent ?? 0),
                (int) ($catchupSent['last_uid'] ?? 0)
            );
            $combined['sent_last_uid'] = $mailbox->last_imap_uid_sent;
        }

        $this->markCatchupRan($mailbox);

        $catchupImported = (int) ($catchupInbox['imported'] ?? 0);
        if (isset($catchupSent) && is_array($catchupSent)) {
            $catchupImported += (int) ($catchupSent['imported'] ?? 0);
        }

        InboxSyncLogger::info('Automatic catch-up inbox sync finished', [
            'mailbox' => $mailbox->email,
            'reason' => $reason,
            'imported' => $catchupImported,
            'skipped' => (int) ($catchupInbox['skipped'] ?? 0),
            'failed' => (int) ($catchupInbox['failed'] ?? 0),
        ]);

        return $combined;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     * @return array<string, mixed>
     */
    protected function mergeSyncResults(array $left, array $right): array
    {
        $merged = $left;
        $merged['imported'] = (int) ($left['imported'] ?? 0) + (int) ($right['imported'] ?? 0);
        $merged['skipped'] = (int) ($left['skipped'] ?? 0) + (int) ($right['skipped'] ?? 0);
        $merged['failed'] = (int) ($left['failed'] ?? 0) + (int) ($right['failed'] ?? 0);
        $merged['errors'] = array_values(array_merge(
            (array) ($left['errors'] ?? []),
            (array) ($right['errors'] ?? [])
        ));

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function primarySyncHadImportFailures(array $result): bool
    {
        return (int) ($result['failed'] ?? 0) > 0
            && (int) ($result['imported'] ?? 0) === 0
            && (int) ($result['skipped'] ?? 0) === 0;
    }

    protected function shouldRunPeriodicCatchup(Email $mailbox): bool
    {
        $hours = max(1, (int) config('imap_sync.auto_catchup_interval_hours', 6));
        $last = Cache::get($this->catchupCacheKey($mailbox));

        if ($last === null) {
            return true;
        }

        try {
            return now()->diffInHours(\Illuminate\Support\Carbon::parse($last)) >= $hours;
        } catch (Throwable) {
            return true;
        }
    }

    protected function markCatchupRan(Email $mailbox): void
    {
        Cache::put(
            $this->catchupCacheKey($mailbox),
            now()->toIso8601String(),
            now()->addDays(30)
        );
    }

    protected function catchupCacheKey(Email $mailbox): string
    {
        return 'inbox_sync_catchup_at:'.$mailbox->id;
    }

    public static function markParserUnavailable(): void
    {
        Cache::put(self::PARSER_DOWN_CACHE_KEY, true, now()->addDays(14));
    }

    public static function consumeParserRecoveryFlag(): bool
    {
        return (bool) Cache::pull(self::PARSER_DOWN_CACHE_KEY, false);
    }

    /**
     * Raise PHP memory/time limits for IMAP sync when the current CLI limit is too low.
     * Skips web requests that already have unlimited memory (-1).
     */
    public static function configureSyncRuntime(): void
    {
        $memoryLimit = trim((string) config('mail_sync.memory_limit', '1G'));
        if ($memoryLimit !== '' && $memoryLimit !== '-1') {
            $currentBytes = self::memoryLimitToBytes((string) ini_get('memory_limit'));
            $targetBytes = self::memoryLimitToBytes($memoryLimit);

            if ($currentBytes !== -1 && ($targetBytes === -1 || $targetBytes > $currentBytes)) {
                @ini_set('memory_limit', $memoryLimit);
            }
        }

        $timeout = (int) config('mail_sync.sync_timeout', 900);
        if ($timeout > 0) {
            @ini_set('max_execution_time', (string) $timeout);
        }

        EmailOpsLogPruner::prune();
    }

    protected static function memoryLimitToBytes(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $unit = strtolower(substr($limit, -1));
        $value = (int) $limit;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => (int) $limit,
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function syncMailboxFolder(
        Email $mailbox,
        int $staffUserId,
        array $folders,
        int $afterUid,
        string $defaultMailType,
        ?\DateTimeInterface $since = null
    ): array {
        $result = [
            'mailbox' => $mailbox->email,
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
            'last_uid' => $afterUid,
            'folder_type' => $defaultMailType,
        ];

        $limit = (int) config('imap_sync.max_messages_per_mailbox', 25);
        if ($since === null && $afterUid <= 0) {
            $limit *= max(1, (int) config('imap_sync.initial_backfill_multiplier', 4));
        } elseif ($since !== null) {
            $limit *= max(1, (int) config('imap_sync.range_sync_multiplier', 4));
        }

        $maxBatches = $since !== null
            ? max(1, (int) config('imap_sync.max_range_sync_batches', 8))
            : max(1, (int) config('imap_sync.max_incremental_batches', 6));

        // Date-range sync pages ascending from UID 0 so a previous DESC watermark jump
        // cannot permanently hide older Sent/Inbox messages inside the selected window.
        // Already-imported messages are skipped as duplicates and the cursor still advances.
        $cursorUid = $since !== null ? 0 : $afterUid;
        $maxUid = $afterUid;
        $lowestFailedUid = null;
        $imapFetchRetry = ImapEmptyResponseRetry::fromConfig();

        try {
            $this->imapFetcher->withFolderSession(
                $mailbox,
                $folders,
                function ($client, $folder) use (
                    $mailbox,
                    $staffUserId,
                    $afterUid,
                    $since,
                    $defaultMailType,
                    $maxBatches,
                    $limit,
                    $imapFetchRetry,
                    &$result,
                    &$cursorUid,
                    &$maxUid,
                    &$lowestFailedUid,
                ): void {
                    for ($batch = 0; $batch < $maxBatches; $batch++) {
                        try {
                            $messages = $imapFetchRetry->fetchOrEmptyPage(
                                fn (): array => $this->imapFetcher->fetchFolderPage(
                                    $client,
                                    $folder,
                                    $mailbox,
                                    $cursorUid,
                                    $limit,
                                    $since,
                                    $this->knownMessageFilter,
                                    $defaultMailType
                                ),
                                [
                                    'mailbox' => $mailbox->email,
                                    'folder_type' => $defaultMailType,
                                    'batch' => $batch + 1,
                                ]
                            );
                        } catch (Throwable $e) {
                            $result['errors'][] = strtoupper($defaultMailType).': '.$e->getMessage();
                            InboxSyncLogger::error('IMAP sync failed', [
                                'mailbox' => $mailbox->email,
                                'folder_type' => $defaultMailType,
                                'batch' => $batch + 1,
                                'error' => $e->getMessage(),
                            ], $e);

                            break;
                        }

                        if ($messages === []) {
                            break;
                        }

                        $batchHighestUid = $cursorUid;

                        foreach ($messages as $message) {
                            $uid = (int) $message['uid'];

                            if (! empty($message['prefetch_skip'])) {
                                $result['skipped']++;
                                $batchHighestUid = max($batchHighestUid, $uid);
                                $maxUid = max($maxUid, $uid);

                                continue;
                            }

                            try {
                                $importResult = $this->importMessage(
                                    $mailbox,
                                    $staffUserId,
                                    $message['raw_eml'],
                                    $uid,
                                    $message['subject'] ?? '',
                                    $defaultMailType
                                );

                                if (! empty($importResult['skipped'])) {
                                    $result['skipped']++;
                                    $batchHighestUid = max($batchHighestUid, $uid);
                                    $maxUid = max($maxUid, $uid);
                                } elseif (! empty($importResult['success'])) {
                                    $result['imported']++;
                                    $batchHighestUid = max($batchHighestUid, $uid);
                                    $maxUid = max($maxUid, $uid);
                                } else {
                                    $result['failed']++;
                                    $result['errors'][] = $importResult['error'] ?? ('Import failed for UID '.$uid);
                                    $lowestFailedUid = $lowestFailedUid === null ? $uid : min($lowestFailedUid, $uid);
                                }
                            } catch (Throwable $e) {
                                $result['failed']++;
                                $result['errors'][] = 'UID '.$uid.': '.$e->getMessage();
                                $lowestFailedUid = $lowestFailedUid === null ? $uid : min($lowestFailedUid, $uid);
                                InboxSyncLogger::error('Synced email import failed', [
                                    'mailbox' => $mailbox->email,
                                    'uid' => $uid,
                                    'error' => $e->getMessage(),
                                ], $e);
                            }

                            unset($message);
                        }

                        $fetchedCount = count($messages);
                        unset($messages);

                        if ($lowestFailedUid !== null) {
                            $cap = max($afterUid, $lowestFailedUid - 1);
                            $batchHighestUid = min($batchHighestUid, $cap);
                            $maxUid = min($maxUid, $cap);
                        }

                        if ($batchHighestUid <= $cursorUid) {
                            break;
                        }
                        $cursorUid = $batchHighestUid;

                        if ($fetchedCount < $limit) {
                            break;
                        }
                    }
                }
            );
        } catch (Throwable $e) {
            $result['errors'][] = strtoupper($defaultMailType).': '.$e->getMessage();
            InboxSyncLogger::error('IMAP sync failed', [
                'mailbox' => $mailbox->email,
                'folder_type' => $defaultMailType,
                'batch' => 1,
                'error' => $e->getMessage(),
            ], $e);
        }

        $result['last_uid'] = self::clampImapWatermarkAfterFailures($afterUid, $maxUid, $lowestFailedUid);

        return $result;
    }

    /**
     * Do not advance the IMAP cursor past a failed UID while higher UIDs imported in the same run.
     */
    public static function clampImapWatermarkAfterFailures(int $afterUid, int $maxUid, ?int $lowestFailedUid): int
    {
        if ($lowestFailedUid === null || $lowestFailedUid <= 0) {
            return max($afterUid, $maxUid);
        }

        $cap = max($afterUid, $lowestFailedUid - 1);

        return max($afterUid, min($maxUid, $cap));
    }

    /**
     * Verify the Python email parser is reachable before importing synced mail.
     */
    public static function isPythonParserAvailable(): bool
    {
        $url = rtrim((string) config('services.python.url', ''), '/');
        if ($url === '') {
            return false;
        }

        try {
            $response = Http::timeout(5)->get($url.'/health');

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{available: bool, url: string, message: string}
     */
    public static function pythonParserStatus(): array
    {
        $url = rtrim((string) config('services.python.url', ''), '/');
        if ($url === '') {
            return [
                'available' => false,
                'url' => '',
                'message' => 'Python email parser URL is not configured.',
            ];
        }

        if (self::isPythonParserAvailable()) {
            return [
                'available' => true,
                'url' => $url,
                'message' => 'Python email parser is available.',
            ];
        }

        return [
            'available' => false,
            'url' => $url,
            'message' => 'Cannot connect to the email processing service at '.$url
                .'. Start the Python parser (python_services/start_services.py) or update PYTHON_SERVICE_URL.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function importMessage(
        Email $mailbox,
        int $staffUserId,
        string $rawEml,
        int $imapUid,
        string $subjectHint,
        string $defaultMailType = 'inbox'
    ): array {
        $tempPath = storage_path('app/temp/imap-sync-'.Str::uuid().'.eml');
        if (! is_dir(dirname($tempPath))) {
            mkdir(dirname($tempPath), 0755, true);
        }

        file_put_contents($tempPath, $rawEml);

        $guard = Auth::guard('admin');
        $previousUser = $guard->user();
        $didLoginStaff = false;

        try {
            $safeName = $this->buildEmlFilename($subjectHint, $imapUid);
            $uploadedFile = new UploadedFile($tempPath, $safeName, 'message/rfc822', null, true);

            $parsedData = $this->uploadController->parseEmailFileForSync($uploadedFile);
            if (! $parsedData || ! empty($parsedData['error']) || (isset($parsedData['success']) && ! $parsedData['success'])) {
                return [
                    'success' => false,
                    'error' => $parsedData['error'] ?? 'Failed to parse synced email',
                ];
            }

            $messageId = trim((string) ($parsedData['message_id'] ?? ''));
            $fileHash = md5($rawEml);

            $match = $this->matchingService->suggestMatches($parsedData);
            $mailType = $defaultMailType === 'sent'
                ? 'sent'
                : ($match['mail_type'] ?? 'inbox');

            // Zoho/mobile may leave an outgoing copy under INBOX. Import it as sent so
            // mail is not lost when Sent-folder IMAP resolution fails. Message-id dedupe
            // prevents a second row if Sent sync later fetches the same message.
            // Do not store the INBOX IMAP UID on a sent row — Sent/INBOX UID namespaces differ
            // and would corrupt last_imap_uid_sent healing.
            $storeImapUid = $imapUid;
            if ($defaultMailType === 'inbox' && $mailType === 'sent') {
                InboxSyncLogger::info('Importing outgoing mail found in INBOX as sent', [
                    'mailbox' => $mailbox->email,
                    'imap_uid' => $imapUid,
                    'subject' => $parsedData['subject'] ?? $subjectHint,
                ]);
                $storeImapUid = null;
            }

            // Read state follows the IMAP folder, not the filing type. A firm-domain
            // sender found in INBOX is still new mail for that mailbox and stays unread.
            $mailIsRead = $defaultMailType === 'sent';

            if ($mailType === 'sent' && $this->isBeforeSentAvailabilityFloor($parsedData)) {
                InboxSyncLogger::info('Skipped sent mail before Sent availability floor', [
                    'mailbox' => $mailbox->email,
                    'imap_uid' => $imapUid,
                    'floor' => self::resolveSentAvailableFrom()?->toDateString(),
                    'subject' => $parsedData['subject'] ?? $subjectHint,
                ]);

                return ['success' => true, 'skipped' => true];
            }

            $staff = Staff::find($staffUserId);
            if ($staff) {
                $guard->login($staff);
                $didLoginStaff = true;
            }

            $recipientTargets = $this->matchingService->autoSyncRecipientClientTargets($parsedData);
            if (count($recipientTargets) >= 2) {
                return $this->importSyncedMessageForRecipientClients(
                    $mailbox,
                    $uploadedFile,
                    $parsedData,
                    $recipientTargets,
                    $mailType,
                    $staffUserId,
                    $storeImapUid,
                    $messageId,
                    $fileHash,
                    $mailIsRead
                );
            }

            $bestMatch = $match['best'] ?? null;
            // Auto-assign only on clear high-confidence matches with a unique matter.
            // Ambiguous clients or multiple active matters stay unassigned for manual review.
            $autoClientId = (int) ($bestMatch['client_id'] ?? 0);
            $autoMatterId = (int) ($bestMatch['client_matter_id'] ?? 0);
            $leadWithoutMatter = $autoClientId > 0
                && $autoMatterId < 1
                && ($bestMatch['record_type'] ?? '') === 'lead'
                && $this->matchingService->allowsFilingWithoutMatter($autoClientId);
            $isAutoAssigned = $autoClientId > 0
                && ($autoMatterId > 0 || $leadWithoutMatter)
                && ! empty($match['is_high_confidence'])
                && empty($match['is_ambiguous']);

            $clientId = $isAutoAssigned ? (int) $bestMatch['client_id'] : null;
            $clientMatterId = $isAutoAssigned ? (int) ($bestMatch['client_matter_id'] ?? 0) : null;
            $clientMatterId = $clientMatterId > 0 ? $clientMatterId : null;
            $recordType = (string) ($bestMatch['record_type'] ?? 'client');

            $duplicateClientScope = $clientId !== null && $clientId > 0 ? $clientId : null;
            if ($this->isDuplicate(
                $mailbox,
                $messageId,
                $storeImapUid ?? 0,
                $mailType,
                $parsedData,
                $fileHash,
                $duplicateClientScope
            )) {
                return ['success' => true, 'skipped' => true];
            }

            $clientUniqueId = $this->resolveStoragePrefix($mailbox, $clientId);

            $import = $this->uploadController->importFromSync(
                $uploadedFile,
                $clientId,
                $clientMatterId,
                $recordType,
                $mailType,
                $staffUserId,
                $clientUniqueId,
                [
                    'mailbox_email' => strtolower(trim($mailbox->email)),
                    'synced_email_id' => $mailbox->id,
                    'sync_assignment_status' => $isAutoAssigned ? 'auto_assigned' : 'unassigned',
                    'imap_uid' => $storeImapUid,
                    'message_id' => $messageId,
                    'sync_source' => $this->currentSyncSource,
                    // New INBOX mail must stay unread. The IMAP \Seen flag is unreliable
                    // (body fetch or webmail access sets it), and filing type is not
                    // the same as the folder the message was fetched from.
                    'mail_is_read' => $mailIsRead,
                ],
                $parsedData
            );

            if (! empty($import['success'])) {
                return $import;
            }

            if (! empty($import['skipped'])) {
                return ['success' => true, 'skipped' => true];
            }

            return [
                'success' => false,
                'error' => $import['error'] ?? 'Import failed',
            ];
        } finally {
            @unlink($tempPath);
            if ($didLoginStaff) {
                $guard->logout();
                if ($previousUser) {
                    $guard->login($previousUser);
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $recipientTargets
     * @return array<string, mixed>
     */
    protected function importSyncedMessageForRecipientClients(
        Email $mailbox,
        UploadedFile $uploadedFile,
        array $parsedData,
        array $recipientTargets,
        string $mailType,
        int $staffUserId,
        ?int $storeImapUid,
        string $messageId,
        string $fileHash,
        bool $mailIsRead = false
    ): array {
        $importedAny = false;
        $errors = [];

        InboxSyncLogger::info('Auto-sync filing message for multiple recipient clients', [
            'mailbox' => $mailbox->email,
            'message_id' => $messageId,
            'client_ids' => array_map(static fn (array $target) => (int) ($target['client_id'] ?? 0), $recipientTargets),
            'subject' => $parsedData['subject'] ?? null,
        ]);

        foreach ($recipientTargets as $target) {
            $clientId = (int) ($target['client_id'] ?? 0);
            if ($clientId <= 0) {
                continue;
            }

            $clientMatterId = (int) ($target['client_matter_id'] ?? 0);
            $clientMatterId = $clientMatterId > 0 ? $clientMatterId : null;

            if ($this->isDuplicate(
                $mailbox,
                $messageId,
                $storeImapUid ?? 0,
                $mailType,
                $parsedData,
                $fileHash,
                $clientId
            )) {
                continue;
            }

            $recordType = (string) ($target['record_type'] ?? 'client');
            $clientUniqueId = $this->resolveStoragePrefix($mailbox, $clientId);

            $import = $this->uploadController->importFromSync(
                $uploadedFile,
                $clientId,
                $clientMatterId,
                $recordType,
                $mailType,
                $staffUserId,
                $clientUniqueId,
                [
                    'mailbox_email' => strtolower(trim($mailbox->email)),
                    'synced_email_id' => $mailbox->id,
                    'sync_assignment_status' => 'auto_assigned',
                    'imap_uid' => $storeImapUid,
                    'message_id' => $messageId,
                    'sync_source' => $this->currentSyncSource,
                    'mail_is_read' => $mailIsRead,
                ],
                $parsedData
            );

            if (! empty($import['success']) && empty($import['skipped'])) {
                $importedAny = true;

                continue;
            }

            if (! empty($import['skipped'])) {
                continue;
            }

            $errors[] = $import['error'] ?? ('Import failed for client '.$clientId);
        }

        if ($importedAny) {
            return ['success' => true];
        }

        if ($errors !== []) {
            return [
                'success' => false,
                'error' => implode('; ', $errors),
            ];
        }

        return ['success' => true, 'skipped' => true];
    }

    protected function isDuplicate(
        Email $mailbox,
        string $messageId,
        int $imapUid,
        string $mailType = 'inbox',
        array $parsedData = [],
        ?string $fileHash = null,
        ?int $clientId = null
    ): bool {
        $mailboxEmail = strtolower(trim($mailbox->email));
        $normalizedMessageId = $this->normalizeMessageId($messageId);
        $scopedClientId = $clientId !== null && $clientId > 0 ? $clientId : null;

        if ($normalizedMessageId !== '') {
            $messageQuery = EmailLog::query()
                ->where(function ($q) use ($normalizedMessageId, $messageId) {
                    $q->where('message_id', $normalizedMessageId)
                        ->orWhere('message_id', $messageId)
                        ->orWhere('message_id', '<'.$normalizedMessageId.'>');
                });

            if ($scopedClientId !== null) {
                $messageQuery->where('client_id', $scopedClientId);
            }

            if ($messageQuery->exists()) {
                return true;
            }
        }

        if ($fileHash !== null && $fileHash !== '') {
            $hashQuery = EmailLog::query()
                ->where('file_hash', $fileHash)
                ->where(function ($q) use ($mailbox, $mailboxEmail) {
                    $q->where('synced_email_id', $mailbox->id)
                        ->orWhereRaw('LOWER(mailbox_email) = ?', [$mailboxEmail]);
                });

            if ($scopedClientId !== null) {
                $hashQuery->where('client_id', $scopedClientId);
            }

            if ($hashQuery->exists()) {
                return true;
            }
        }

        if ($imapUid > 0) {
            $uidQuery = EmailLog::query()
                ->where('synced_email_id', $mailbox->id)
                ->where('imap_uid', $imapUid)
                ->where('mail_body_type', $mailType);

            if ($scopedClientId !== null) {
                $uidQuery->where('client_id', $scopedClientId);
            }

            if ($uidQuery->exists()) {
                return true;
            }
        }

        return $this->isFuzzyMailboxDuplicate($mailbox, $parsedData, $scopedClientId);
    }

    protected function normalizeMessageId(string $messageId): string
    {
        $messageId = trim($messageId);
        if ($messageId === '') {
            return '';
        }

        if (preg_match('/^<(.+)>$/', $messageId, $matches)) {
            return trim($matches[1]);
        }

        return $messageId;
    }

    /**
     * Match same logical email across Sent/Inbox folders or date catch-up re-fetches.
     */
    protected function isFuzzyMailboxDuplicate(Email $mailbox, array $parsedData, ?int $clientId = null): bool
    {
        $subject = strtolower(trim((string) ($parsedData['subject'] ?? '')));
        $sender = strtolower(trim((string) ($parsedData['sender_email'] ?? $parsedData['from_mail'] ?? '')));
        $mailboxEmail = strtolower(trim($mailbox->email));
        $scopedClientId = $clientId !== null && $clientId > 0 ? $clientId : null;

        if ($subject === '') {
            return false;
        }

        // If same sender, same subject, and same sent time exists anywhere in email_logs
        // or for this mailbox, detect as duplicate so cross-mailbox or multi-sync runs don't dupe it.
        $dupQuery = EmailLog::query()
            ->where(function ($q) use ($mailbox, $mailboxEmail, $scopedClientId) {
                $q->where('synced_email_id', $mailbox->id)
                    ->orWhereRaw('LOWER(mailbox_email) = ?', [$mailboxEmail]);
                if ($scopedClientId === null) {
                    $q->orWhereNotNull('client_id');
                }
            })
            ->whereRaw('LOWER(subject) = ?', [$subject]);

        if ($scopedClientId !== null) {
            $dupQuery->where('client_id', $scopedClientId);
        }

        if ($sender !== '') {
            $dupQuery->where(function ($q) use ($sender, $mailboxEmail) {
                $q->whereRaw('LOWER(from_mail) LIKE ?', ['%'.$sender.'%'])
                    ->orWhereRaw('LOWER(from_mail) LIKE ?', ['%'.$mailboxEmail.'%']);
            });
        }

        $sentAt = $this->resolveParsedSentTime($parsedData);
        if ($sentAt !== null) {
            $dupQuery->whereBetween('fetch_mail_sent_time', [
                $sentAt->copy()->subMinutes(5),
                $sentAt->copy()->addMinutes(5),
            ]);
        }

        return $dupQuery->exists();
    }

    protected function resolveParsedSentTime(array $parsedData): ?Carbon
    {
        foreach (['sent_date', 'received_date'] as $key) {
            if (empty($parsedData[$key])) {
                continue;
            }

            try {
                return $this->uploadController->parseEmailDateTimeForStorage((string) $parsedData[$key]);
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $parsedData
     */
    protected function isBeforeSentAvailabilityFloor(array $parsedData): bool
    {
        $floor = self::resolveSentAvailableFrom();
        if ($floor === null) {
            return false;
        }

        $sentAt = $this->resolveParsedSentTime($parsedData);
        if ($sentAt === null) {
            return false;
        }

        return $sentAt->lt($floor);
    }

    protected function resolveStoragePrefix(Email $mailbox, ?int $clientId): string
    {
        if ($clientId) {
            $clientRef = Admin::query()->where('id', $clientId)->value('client_id');

            return ! empty($clientRef)
                ? (string) $clientRef
                : 'client_'.$clientId;
        }

        $safeMailbox = preg_replace('/[^a-zA-Z0-9\-_.@]/', '_', strtolower($mailbox->email));

        return config('imap_sync.unassigned_storage_prefix', 'sync-inbox').'/'.$safeMailbox;
    }

    protected function buildEmlFilename(string $subject, int $uid): string
    {
        $slug = Str::slug(Str::limit($subject, 60, ''), '-');
        if ($slug === '') {
            $slug = 'message';
        }

        return $slug.'-'.$uid.'.eml';
    }

    protected function markSyncError(Email $mailbox, string $error): void
    {
        $mailbox->last_synced_at = now();
        $mailbox->last_sync_error = Str::limit($error, 2000);
        $mailbox->save();
    }

    /**
     * Human label for the "today from configured start time" range.
     */
    public static function todaySyncRangeLabel(): string
    {
        return 'Today (from '.self::formatTodaySyncStartForDisplay().')';
    }

    /**
     * Human label for the "yesterday from 6:00 am" range.
     */
    public static function yesterday6amSyncRangeLabel(): string
    {
        return 'Yesterday 6:00 am';
    }

    /**
     * Human label for the unassigned-mail availability floor range.
     */
    public static function from10AugSyncRangeLabel(): string
    {
        $floor = self::resolveUnassignedAvailableFrom();
        if ($floor === null) {
            return 'From 10 Aug 2026';
        }

        return 'From '.$floor->format('j M Y').' (delete older unassigned)';
    }

    /**
     * Sync ranges for Admin / Super Admin on the Unassigned mail tab.
     *
     * @return array<string, string>
     */
    public static function adminUnassignedSyncRangeOptions(): array
    {
        return [
            '10min' => '10 minutes',
            '20min' => '20 minutes',
            '1hour' => '1 hour',
            '2hours' => '2 hours',
            '5hours' => '5 hours',
            'today' => self::todaySyncRangeLabel(),
            'yesterday6am' => self::yesterday6amSyncRangeLabel(),
            '2days' => 'Last 2 days',
            '5days' => 'Last 5 days',
            '1week' => 'Last 1 week',
            '2weeks' => 'Last 2 weeks',
            '1month' => 'Last 1 month',
            'full' => 'Full (reset & backfill)',
        ];
    }

    /**
     * Sync range choices shown on the Unassigned mail tab.
     *
     * @return array<string, string>
     */
    public static function syncRangeOptionsForUnassignedTab(Staff $staff): array
    {
        if ($staff->canViewAllSyncedInboxMail()) {
            return self::adminUnassignedSyncRangeOptions();
        }

        return [
            'today' => self::todaySyncRangeLabel(),
        ];
    }

    public static function isValidSyncRangeForStaff(Staff $staff, string $range): bool
    {
        $normalized = strtolower(trim($range));

        return array_key_exists($normalized, self::syncRangeOptionsForUnassignedTab($staff));
    }

    /**
     * @return array<string, string>
     */
    public static function syncRangeOptions(): array
    {
        return [
            '10min' => '10 minutes',
            '30min' => '30 minutes',
            '1hour' => '1 hrs',
            '2hours' => '2 hrs',
            '5hours' => '5 hrs',
            'today' => self::todaySyncRangeLabel(),
            'yesterday6am' => self::yesterday6amSyncRangeLabel(),
            '2days' => 'Last 2 days',
            '5days' => 'Last 5 days',
            '1week' => 'Last 1 week',
            '2weeks' => 'Last 2 weeks',
            '1month' => 'Last 1 month',
            'full' => 'Full (reset & backfill)',
        ];
    }

    public static function deleteUnassignedDbOnlyLabel(): string
    {
        $floor = self::resolveUnassignedAvailableFrom();
        $date = $floor ? $floor->format('j M Y') : '10 Aug 2026';

        return 'Remove before '.$date.' from this list (CRM DB only)';
    }

    public static function deleteUnassignedDbAndZohoLabel(): string
    {
        $floor = self::resolveUnassignedAvailableFrom();
        $date = $floor ? $floor->format('j M Y') : '10 Aug 2026';

        return 'Remove before '.$date.' from this list (CRM + Zoho)';
    }

    public static function isPurgeOnlySyncRange(string $range): bool
    {
        return in_array(strtolower(trim($range)), [
            'delete_unassigned_db',
            'delete_unassigned_db_only',
            'delete_unassigned_db_zoho',
            'delete_unassigned_db_server',
        ], true);
    }

    public static function purgeRangeDeletesFromImap(string $range): bool
    {
        return in_array(strtolower(trim($range)), [
            'delete_unassigned_db_zoho',
            'delete_unassigned_db_server',
        ], true);
    }

    public static function isValidSyncRange(string $range): bool
    {
        return array_key_exists(strtolower(trim($range)), self::syncRangeOptions());
    }

    /**
     * Earliest calendar date when unassigned synced mail may appear (app timezone).
     */
    public static function resolveUnassignedAvailableFrom(): ?Carbon
    {
        $raw = trim((string) config('imap_sync.unassigned_available_from', '2026-08-10'));
        if ($raw === '') {
            return null;
        }

        try {
            $timezone = (string) config('app.timezone', 'UTC');

            return Carbon::parse($raw, $timezone)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Earliest calendar date for Zoho Sent-folder sync (app timezone).
     * Incoming/INBOX sync ignores this floor.
     */
    public static function resolveSentAvailableFrom(): ?Carbon
    {
        $raw = trim((string) config('imap_sync.sent_available_from', '2026-08-12'));
        if ($raw === '') {
            return null;
        }

        try {
            $timezone = (string) config('app.timezone', 'UTC');

            return Carbon::parse($raw, $timezone)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Sent sync never fetches earlier than sent_available_from.
     */
    protected function clampSentSyncSince(?\DateTimeInterface $since): ?Carbon
    {
        $floor = self::resolveSentAvailableFrom();
        if ($floor === null) {
            return $since !== null ? Carbon::parse($since) : null;
        }

        if ($since === null) {
            return $floor->copy();
        }

        $requested = Carbon::parse($since);

        return $requested->lt($floor) ? $floor->copy() : $requested;
    }

    /**
     * Earliest datetime for the "From 10 Aug" sync range (app timezone).
     */
    public static function resolveFrom10AugSyncSince(?\DateTimeInterface $relativeTo = null): Carbon
    {
        $floor = self::resolveUnassignedAvailableFrom();
        if ($floor !== null) {
            return $floor->copy();
        }

        $timezone = (string) config('app.timezone', 'UTC');
        $base = $relativeTo !== null
            ? Carbon::parse($relativeTo)->timezone($timezone)
            : now($timezone);

        return $base->copy()->year(2026)->month(8)->day(10)->startOfDay();
    }

    /**
     * Configured wall-clock start for the "today" sync range (app timezone).
     *
     * @return array{0: int, 1: int} [hour, minute]
     */
    public static function todaySyncStartParts(): array
    {
        $raw = trim((string) config('imap_sync.today_sync_start', '09:00'));
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $raw, $matches)) {
            return [9, 0];
        }

        $hour = max(0, min(23, (int) $matches[1]));
        $minute = max(0, min(59, (int) $matches[2]));

        return [$hour, $minute];
    }

    public static function formatTodaySyncStartForDisplay(): string
    {
        [$hour, $minute] = self::todaySyncStartParts();
        $period = $hour >= 12 ? 'pm' : 'am';
        $hour12 = $hour % 12;
        if ($hour12 === 0) {
            $hour12 = 12;
        }

        return sprintf('%d:%02d %s', $hour12, $minute, $period);
    }

    /**
     * Earliest datetime allowed for the "today" range (app timezone).
     */
    public static function resolveTodaySyncSince(?\DateTimeInterface $relativeTo = null): Carbon
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $base = $relativeTo !== null
            ? Carbon::parse($relativeTo)->timezone($timezone)
            : now($timezone);
        [$hour, $minute] = self::todaySyncStartParts();

        return $base->copy()->startOfDay()->setTime($hour, $minute, 0);
    }

    /**
     * Earliest datetime allowed for the "yesterday 6:00 am" range (app timezone).
     */
    public static function resolveYesterday6amSyncSince(?\DateTimeInterface $relativeTo = null): Carbon
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $base = $relativeTo !== null
            ? Carbon::parse($relativeTo)->timezone($timezone)
            : now($timezone);

        return $base->copy()->subDay()->startOfDay()->setTime(6, 0, 0);
    }

    public static function resolveSyncSince(string $range): ?Carbon
    {
        $normalized = strtolower(trim($range));
        if ($normalized === 'full') {
            return null;
        }

        $timezone = (string) config('app.timezone', 'UTC');
        $now = now($timezone);
        $todayFloor = self::resolveTodaySyncSince($now);

        $since = match ($normalized) {
            '10min', '10minutes', '10_minutes' => $now->copy()->subMinutes(10),
            '20min', '20minutes', '20_minutes' => $now->copy()->subMinutes(20),
            '30min', '30minutes', '30_minutes' => $now->copy()->subMinutes(30),
            '1hour', '1hrs', '1_hour', '1_hrs' => $now->copy()->subHours(1),
            '2hours', '2hrs', '2_hours', '2_hrs' => $now->copy()->subHours(2),
            '5hours', '5hrs', '5_hours', '5_hrs' => $now->copy()->subHours(5),
            '2days' => $now->copy()->subDays(1)->startOfDay(),
            '5days' => $now->copy()->subDays(4)->startOfDay(),
            '1week' => $now->copy()->subDays(6)->startOfDay(),
            '2weeks' => $now->copy()->subDays(13)->startOfDay(),
            '1month' => $now->copy()->subDays(29)->startOfDay(),
            'yesterday6am', 'yesterday_6am' => self::resolveYesterday6amSyncSince($now),
            'from10aug', 'from_10_aug', 'from10aug2026' => self::resolveFrom10AugSyncSince($now),
            'today' => $todayFloor,
            default => $todayFloor,
        };

        // Short "lookback" ranges must not pull mail from before today's start time.
        $isShortLookback = in_array($normalized, [
            '10min', '10minutes', '10_minutes',
            '20min', '20minutes', '20_minutes',
            '30min', '30minutes', '30_minutes',
            '1hour', '1hrs', '1_hour', '1_hrs',
            '2hours', '2hrs', '2_hours', '2_hrs',
            '5hours', '5hrs', '5_hours', '5_hrs',
        ], true);

        if ($isShortLookback && $since->lt($todayFloor)) {
            return $todayFloor;
        }

        return $since;
    }

    /**
     * Active CRM mailboxes that may be selected for manual inbox sync.
     * Only accounts with a Zoho / IMAP app password are eligible.
     *
     * @return list<string>
     */
    public static function syncableMailboxAddresses(): array
    {
        if (self::$syncableMailboxAddressesCache !== null) {
            return self::$syncableMailboxAddressesCache;
        }

        $query = Email::query()
            ->where('status', true)
            ->where('sync_enabled', true);
        self::applyMailboxHasZohoPasswordScope($query);
        self::applyExcludedMailboxesScope($query);

        return self::$syncableMailboxAddressesCache = $query
            ->orderBy('email')
            ->pluck('email')
            ->map(static fn ($address) => strtolower(trim((string) $address)))
            ->filter(static fn (string $address) => $address !== '')
            ->values()
            ->all();
    }

    public static function findSyncableMailbox(string $email): ?Email
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '' || self::isMailboxExcluded($normalized)) {
            return null;
        }

        $query = Email::query()
            ->where('status', true)
            ->where('sync_enabled', true)
            ->whereRaw('LOWER(email) = ?', [$normalized]);
        self::applyMailboxHasZohoPasswordScope($query);

        return $query->first();
    }

    /**
     * Restrict mailbox queries to rows that have a Zoho/IMAP password configured.
     */
    public static function applyMailboxHasZohoPasswordScope($query): void
    {
        $query->whereNotNull('password')
            ->where('password', '!=', '')
            ->whereRaw("TRIM(password) != ''");
    }

    /**
     * @return list<string>
     */
    public static function excludedMailboxAddresses(): array
    {
        $configured = config('imap_sync.excluded_mailboxes', []);
        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($address) => strtolower(trim((string) $address)),
            $configured
        ))));
    }

    public static function isMailboxExcluded(string $email): bool
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return false;
        }

        return in_array($normalized, self::excludedMailboxAddresses(), true);
    }

    /**
     * Skip hard-excluded Zoho mailboxes (Inbox + Sent).
     */
    public static function applyExcludedMailboxesScope($query): void
    {
        $excluded = self::excludedMailboxAddresses();
        if ($excluded === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($excluded), '?'));
        $query->whereRaw('LOWER(email) NOT IN ('.$placeholders.')', $excluded);
    }

    /**
     * @return list<int>
     */
    public static function syncableMailboxIds(): array
    {
        if (self::$syncableMailboxIdsCache !== null) {
            return self::$syncableMailboxIdsCache;
        }

        $query = Email::query()
            ->where('status', true)
            ->where('sync_enabled', true);
        self::applyMailboxHasZohoPasswordScope($query);
        self::applyExcludedMailboxesScope($query);

        return self::$syncableMailboxIdsCache = $query->pluck('id')->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * PHPUnit only: static mailbox caches survive RefreshDatabase in the same process.
     */
    public static function forgetSyncableMailboxCacheForTesting(): void
    {
        self::$syncableMailboxAddressesCache = null;
        self::$syncableMailboxIdsCache = null;
    }

    /**
     * Limit synced inbox lists to mail imported from mailboxes that have a Zoho password.
     */
    public static function applySyncedMailboxHasZohoPasswordFilter($query): void
    {
        if (! Schema::hasColumn('email_logs', 'synced_email_id')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $ids = self::syncableMailboxIds();
        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('synced_email_id', $ids);
    }

    /**
     * @return list<string>
     */
    public static function allowedSyncMailboxAddressesForStaff(Staff $staff): array
    {
        $addresses = self::mailboxAddressesForStaff((int) $staff->id, $staff->email);
        if ($addresses === [] && trim((string) $staff->email) !== '') {
            $addresses = [strtolower(trim((string) $staff->email))];
        }

        $allowed = array_values(array_unique(array_filter(array_map(
            static fn (string $address): string => strtolower(trim($address)),
            $addresses
        ))));

        if ($allowed === []) {
            return [];
        }

        $syncable = self::syncableMailboxAddresses();

        return array_values(array_intersect($allowed, $syncable));
    }

    /**
     * @param  list<string>|null  $mailboxAddresses
     */
    public function resetUidTracking(?string $mailboxFilter = null, ?array $mailboxAddresses = null): int
    {
        $query = Email::query()
            ->where('status', true)
            ->where('sync_enabled', true);
        self::applyExcludedMailboxesScope($query);

        if ($mailboxFilter !== null && $mailboxFilter !== '') {
            $query->whereRaw('LOWER(email) = ?', [strtolower(trim($mailboxFilter))]);
        } elseif ($mailboxAddresses !== null && $mailboxAddresses !== []) {
            $normalized = array_values(array_unique(array_filter(array_map(
                static fn (string $address): string => strtolower(trim($address)),
                $mailboxAddresses
            ))));
            if ($normalized !== []) {
                $query->where(function ($builder) use ($normalized) {
                    foreach ($normalized as $address) {
                        $builder->orWhereRaw('LOWER(email) = ?', [$address]);
                    }
                });
            }
        }

        return $query->update([
            'last_imap_uid' => null,
            'last_imap_uid_sent' => null,
        ]);
    }

    /**
     * Staff login email used for To/Cc visibility matching.
     *
     * @return list<string>
     */
    public static function staffLoginEmailsForSyncFilter(Staff $staff): array
    {
        $email = strtolower(trim((string) ($staff->email ?? '')));

        return $email !== '' ? [$email] : [];
    }

    /**
     * Staff login + linked mailbox addresses for synced inbox visibility.
     *
     * @return list<string>
     */
    public static function staffRecipientEmailsForSyncFilter(Staff $staff): array
    {
        $emails = self::staffLoginEmailsForSyncFilter($staff);

        foreach (self::mailboxAddressesForStaff((int) $staff->id, $staff->email) as $address) {
            $emails[] = strtolower(trim($address));
        }

        return array_values(array_unique(array_filter($emails)));
    }

    /**
     * Normalize a single parsed recipient (plain email or "Name <email>") for storage/matching.
     */
    public static function normalizeRecipientEntry(string $entry): string
    {
        $entry = trim($entry);
        if ($entry === '') {
            return '';
        }

        $lower = strtolower($entry);
        if (preg_match('/<([^>]+)>/', $lower, $matches)) {
            $lower = strtolower(trim($matches[1]));
        }

        if (filter_var($lower, FILTER_VALIDATE_EMAIL)) {
            return $lower;
        }

        if (preg_match('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $entry, $matches)) {
            return strtolower($matches[0]);
        }

        return $lower;
    }

    /**
     * True synced inbox queue items still waiting for a client (excludes assigned mail).
     */
    public static function applyUnassignedSyncedInboxScope($query): void
    {
        self::applyUnassignedSyncedInboxScopeWithoutAvailabilityFloor($query);
        self::applySyncedMailboxHasZohoPasswordFilter($query);
        self::applySyncedMailAvailabilityFloor($query);
    }

    /**
     * SQL expression for the effective mail date shown in Unassigned/Inbox lists.
     */
    public static function syncedMailEffectiveDateSql(): string
    {
        return 'COALESCE(fetch_mail_sent_time, received_date, created_at)';
    }

    /**
     * Hide synced mail whose effective date is before the availability floor.
     */
    public static function applySyncedMailAvailabilityFloor($query): void
    {
        $availableFrom = self::resolveUnassignedAvailableFrom();
        if ($availableFrom === null) {
            return;
        }

        $query->whereRaw(
            self::syncedMailEffectiveDateSql().' >= ?',
            [$availableFrom->format('Y-m-d H:i:s')]
        );
    }

    /**
     * Delete unassigned Zoho-synced emails older than the availability floor.
     *
     * @param  list<string>|null  $mailboxAddresses  Lowercase mailbox emails to scope (null = all)
     * @return array{
     *     deleted: int,
     *     cutoff: string|null,
     *     imap_deleted: int,
     *     imap_missing: int,
     *     imap_failed: int,
     *     imap_errors: list<string>
     * }
     */
    public function purgeUnassignedSyncedBeforeAvailabilityFloor(
        ?array $mailboxAddresses = null,
        bool $deleteFromImap = false
    ): array {
        $empty = [
            'deleted' => 0,
            'cutoff' => null,
            'imap_deleted' => 0,
            'imap_missing' => 0,
            'imap_failed' => 0,
            'imap_errors' => [],
        ];

        $floor = self::resolveUnassignedAvailableFrom();
        if ($floor === null) {
            return $empty;
        }

        $cutoff = $floor->format('Y-m-d H:i:s');
        $query = EmailLog::query();
        self::applyUnassignedSyncedInboxScopeWithoutAvailabilityFloor($query);

        $query->whereRaw(self::syncedMailEffectiveDateSql().' < ?', [$cutoff]);

        if ($mailboxAddresses !== null) {
            $normalized = array_values(array_unique(array_filter(array_map(
                static fn ($address) => strtolower(trim((string) $address)),
                $mailboxAddresses
            ))));

            if ($normalized === []) {
                return array_merge($empty, ['cutoff' => $floor->toDateString()]);
            }

            $mailboxIds = Email::query()
                ->where(function ($mailboxQuery) use ($normalized) {
                    foreach ($normalized as $address) {
                        $mailboxQuery->orWhereRaw('LOWER(email) = ?', [$address]);
                    }
                })
                ->pluck('id')
                ->all();

            if ($mailboxIds === []) {
                return array_merge($empty, ['cutoff' => $floor->toDateString()]);
            }

            $query->whereIn('synced_email_id', $mailboxIds);
        }

        $rows = $query->get(['id', 'imap_uid', 'synced_email_id', 'mail_body_type']);
        if ($rows->isEmpty()) {
            return array_merge($empty, ['cutoff' => $floor->toDateString()]);
        }

        $imapDeleted = 0;
        $imapMissing = 0;
        $imapFailed = 0;
        $imapErrors = [];

        if ($deleteFromImap) {
            $inboxFolder = (string) (((array) config('imap_sync.folders', ['INBOX']))[0] ?? 'INBOX');
            $sentFolder = (string) (((array) config('imap_sync.sent_folders', ['Sent']))[0] ?? 'Sent');
            $grouped = [];

            foreach ($rows as $row) {
                $mailboxId = (int) ($row->synced_email_id ?? 0);
                $uid = (int) ($row->imap_uid ?? 0);
                if ($mailboxId <= 0 || $uid <= 0) {
                    continue;
                }

                $folderType = strtolower(trim((string) ($row->mail_body_type ?? 'inbox')));
                $folderName = $folderType === 'sent' ? $sentFolder : $inboxFolder;
                $grouped[$mailboxId][$folderName][] = $uid;
            }

            $mailboxesById = Email::query()
                ->whereIn('id', array_keys($grouped))
                ->get()
                ->keyBy('id');

            foreach ($grouped as $mailboxId => $folders) {
                $mailbox = $mailboxesById->get($mailboxId);
                if (! $mailbox) {
                    $imapFailed += array_sum(array_map('count', $folders));
                    $imapErrors[] = 'Mailbox id '.$mailboxId.' not found for IMAP delete.';

                    continue;
                }

                foreach ($folders as $folderName => $uids) {
                    try {
                        $imapResult = $this->imapFetcher->deleteMessagesByUids(
                            $mailbox,
                            array_values(array_unique($uids)),
                            (string) $folderName
                        );
                        $imapDeleted += (int) ($imapResult['deleted'] ?? 0);
                        $imapMissing += (int) ($imapResult['missing'] ?? 0);
                        $imapFailed += (int) ($imapResult['failed'] ?? 0);
                        foreach (($imapResult['errors'] ?? []) as $error) {
                            $imapErrors[] = $mailbox->email.' / '.$folderName.': '.$error;
                        }
                    } catch (Throwable $e) {
                        $imapFailed += count($uids);
                        $imapErrors[] = $mailbox->email.' / '.$folderName.': '.$e->getMessage();
                        InboxSyncLogger::error('IMAP purge of unassigned mail failed', [
                            'mailbox' => $mailbox->email,
                            'folder' => $folderName,
                            'error' => $e->getMessage(),
                        ], $e);
                    }
                }
            }
        }

        $ids = $rows->pluck('id')->all();
        DB::table('email_label_email_log')->whereIn('email_log_id', $ids)->delete();
        EmailLogAttachment::whereIn('email_log_id', $ids)->delete();
        $deleted = EmailLog::query()->whereIn('id', $ids)->delete();

        InboxSyncLogger::info('Purged unassigned synced mail before availability floor', [
            'cutoff' => $floor->toDateString(),
            'deleted' => $deleted,
            'imap_deleted' => $imapDeleted,
            'imap_missing' => $imapMissing,
            'imap_failed' => $imapFailed,
            'delete_from_imap' => $deleteFromImap,
            'mailboxes' => $mailboxAddresses,
        ]);

        return [
            'deleted' => (int) $deleted,
            'cutoff' => $floor->toDateString(),
            'imap_deleted' => $imapDeleted,
            'imap_missing' => $imapMissing,
            'imap_failed' => $imapFailed,
            'imap_errors' => array_values(array_slice($imapErrors, 0, 20)),
        ];
    }

    /**
     * Unassigned synced scope without the availability-date floor (for purge queries).
     */
    public static function applyUnassignedSyncedInboxScopeWithoutAvailabilityFloor($query): void
    {
        if (! Schema::hasColumn('email_logs', 'sync_assignment_status')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('sync_assignment_status', ['unassigned', 'unlinked'])
            ->where(function ($clientQuery) {
                $clientQuery->whereNull('client_id')
                    ->orWhere('client_id', 0);
            });

        if (Schema::hasColumn('email_logs', 'synced_email_id')) {
            $query->whereNotNull('synced_email_id');
        }
    }

    /**
     * All Zoho-synced inbox mail (assigned + unassigned) from mailboxes with a Zoho password.
     */
    public static function applyAllSyncedInboxScope($query): void
    {
        if (Schema::hasColumn('email_logs', 'synced_email_id')) {
            $query->whereNotNull('synced_email_id');
            self::applySyncedMailboxHasZohoPasswordFilter($query);
        } else {
            $query->whereRaw('1 = 0');
        }
    }

    /**
     * Top-nav badge: rows that are unassigned only (excludes manual-upload-match rows; matches Unassigned tab badge).
     */
    public static function countUnassignedSyncedInboxMailForNavBadge(Staff $staff): int
    {
        return (int) (self::unassignedInboxCountBreakdown($staff)['unassigned_only_count'] ?? 0);
    }

    /**
     * @return array{
     *     total: int,
     *     unassigned_only_count: int,
     *     manual_upload_match_count: int
     * }
     */
    public static function unassignedInboxCountBreakdown(Staff $staff, ?string $mailboxFilter = null): array
    {
        $cacheKey = 'unassigned_inbox_breakdown_'.$staff->id.'_'.md5((string) $mailboxFilter);

        return Cache::remember($cacheKey, 120, function () use ($staff, $mailboxFilter) {
            $total = self::countUnassignedSyncedInboxMail($staff, false, $mailboxFilter);
            $manualMatchCount = app(ManualUploadThreadMatchService::class)
                ->countUnassignedWithManualUploadMatch($staff, $mailboxFilter);

            return [
                'total' => $total,
                'unassigned_only_count' => max(0, $total - $manualMatchCount),
                'manual_upload_match_count' => $manualMatchCount,
            ];
        });
    }

    public static function countUnassignedSyncedInboxMail(
        Staff $staff,
        bool $excludeManualUploadTwins = false,
        ?string $mailboxFilter = null
    ): int {
        if (! Schema::hasColumn('email_logs', 'sync_assignment_status')) {
            return 0;
        }

        $query = EmailLog::query();
        self::applyUnassignedSyncedInboxScope($query);
        self::applySyncedInboxVisibilityFilter($query, $staff);
        EmailLog::applyExcludeCalendarInvitesFromMailLists($query);

        if ($mailboxFilter !== null && trim($mailboxFilter) !== '') {
            self::applySyncedMailboxListFilter($query, $mailboxFilter);
        }

        if ($excludeManualUploadTwins) {
            self::applyExcludeUnassignedWithManualUploadTwin($query);
        }

        return (int) $query->count();
    }

    /**
     * Drop unassigned synced rows that duplicate a manual upload already filed on a client matter.
     */
    public static function applyExcludeUnassignedWithManualUploadTwin($query): void
    {
        $uploadSource = EmailLog::SYNC_SOURCE_UPLOAD;

        $query->whereNotExists(function ($sub) use ($uploadSource) {
            $sub->selectRaw('1')
                ->from('email_logs as manual')
                ->whereNotNull('manual.client_id')
                ->where('manual.client_id', '>', 0)
                ->whereNotNull('manual.client_matter_id')
                ->where('manual.client_matter_id', '>', 0)
                ->where(function ($synced) {
                    $synced->whereNull('manual.synced_email_id')
                        ->orWhere('manual.synced_email_id', 0);
                })
                ->where(function ($origin) use ($uploadSource) {
                    $origin->where('manual.sync_source', $uploadSource)
                        ->orWhere('manual.conversion_type', 'conversion_email_fetch')
                        ->orWhereNotNull('manual.uploaded_doc_id');
                })
                ->where(function ($match) {
                    $match->where(function ($messageId) {
                        $messageId->whereNotNull('email_logs.message_id')
                            ->where('email_logs.message_id', '!=', '')
                            ->whereNotNull('manual.message_id')
                            ->where('manual.message_id', '!=', '')
                            ->where(function ($ids) {
                                $ids->whereColumn('manual.message_id', 'email_logs.message_id')
                                    ->orWhereRaw(
                                        'LOWER(TRIM(BOTH \'<> \' FROM manual.message_id)) = LOWER(TRIM(BOTH \'<> \' FROM email_logs.message_id))'
                                    );
                            });
                    })->orWhere(function ($hash) {
                        $hash->whereNotNull('email_logs.file_hash')
                            ->where('email_logs.file_hash', '!=', '')
                            ->whereColumn('manual.file_hash', 'email_logs.file_hash');
                    });
                });
        });
    }

    /**
     * Filter synced inbox lists to mail addressed To the selected mailbox only.
     */
    public static function applySyncedMailboxListFilter($query, string $mailboxEmail): void
    {
        $email = strtolower(trim($mailboxEmail));
        if ($email === '') {
            return;
        }

        $query->where(function ($match) use ($email) {
            self::applyStaffEmailFieldMatch($match, 'to_mail', $email);
        });
    }

    /**
     * Limit synced inbox lists to mail addressed to the staff member.
     * Native Super Admin and staff with can_view_all_synced_inbox_mail see all
     * synced mail; every other role must appear in To, Cc, or Bcc.
     */
    public static function applySyncedInboxVisibilityFilter($query, Staff $staff): void
    {
        if ($staff->canViewAllSyncedInboxMail()) {
            return;
        }

        $loginEmails = self::staffLoginEmailsForSyncFilter($staff);

        if ($loginEmails === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($outer) use ($loginEmails) {
            foreach ($loginEmails as $email) {
                $outer->orWhere(function ($match) use ($email) {
                    self::applyRecipientEmailMatch($match, 'to_mail', $email);
                    self::applyRecipientEmailMatch($match, 'cc', $email);
                    self::applyRecipientEmailMatch($match, 'bcc', $email);
                });
            }
        });
    }

    protected static function applyRecipientEmailMatch($query, string $column, string $email): void
    {
        if (! in_array($column, ['to_mail', 'cc', 'bcc'], true)) {
            return;
        }

        $query->orWhere(function ($recipient) use ($column, $email) {
            self::applyStaffEmailFieldMatch($recipient, $column, $email);
        });
    }

    protected static function applyStaffEmailFieldMatch($query, string $column, string $email): void
    {
        if (! in_array($column, ['to_mail', 'cc', 'bcc', 'from_mail'], true)) {
            return;
        }

        $columnExpr = 'LOWER(COALESCE('.$column.', \'\'))';

        $query->whereRaw($columnExpr.' = ?', [$email])
            ->orWhereRaw($columnExpr.' LIKE ?', ['%<'.$email.'>%'])
            ->orWhereRaw($columnExpr.' LIKE ?', ['%'.$email.'%']);

        foreach ([',', ';'] as $separator) {
            $query->orWhereRaw($columnExpr.' LIKE ?', [$email.$separator.'%'])
                ->orWhereRaw($columnExpr.' LIKE ?', ['%'.$separator.$email.$separator.'%'])
                ->orWhereRaw($columnExpr.' LIKE ?', ['%'.$separator.$email]);
        }
    }

    /**
     * Mailboxes the given staff member may view (shared + own email match).
     *
     * @return list<string>
     */
    public static function mailboxAddressesForStaff(int $staffId, ?string $staffEmail = null): array
    {
        $addresses = [];

        $accounts = Email::query()
            ->where('status', true)
            ->orderBy('email')
            ->get();

        foreach ($accounts as $account) {
            if ($account->isSharedWithStaff($staffId)) {
                $addresses[] = strtolower(trim($account->email));

                continue;
            }

            if ($staffEmail && strcasecmp(trim($account->email), trim($staffEmail)) === 0) {
                $addresses[] = strtolower(trim($account->email));

                continue;
            }

            if ((int) ($account->resolveOwnerStaffId() ?? 0) === $staffId) {
                $addresses[] = strtolower(trim($account->email));
            }
        }

        return array_values(array_unique(array_filter($addresses)));
    }
}
