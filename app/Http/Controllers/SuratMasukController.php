<?php

namespace App\Http\Controllers;

use App\SuratMasuk;
use App\AgendaPimpinan;
use App\VirtualMeeting;
use App\KlasifikasiKode;
use App\KategoriSurat;
use App\User;
use App\Disposisi;
use App\Services\WhatsAppNotificationService;
use App\Services\DocumentPreviewService;
use App\Services\PtaAnnouncementClient;
use App\Support\DocumentFilename;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SuratMasukController extends Controller
{
    protected $waService;
    protected $documentPreviewService;

    public function __construct(WhatsAppNotificationService $waService, DocumentPreviewService $documentPreviewService)
    {
        $this->middleware('auth');
        $this->waService = $waService;
        $this->documentPreviewService = $documentPreviewService;
    }

    public function index(Request $request)
    {
        $user = auth()->user();
        $user->loadMissing('jabatan', 'activeJabatanDelegations.jabatan');

        $hasDelegationFilter = $user->hasActiveJabatanDelegation();
        $allowedWorkflowFilters = $hasDelegationFilter
            ? ['all', 'direct', 'delegated']
            : ['all', 'disposition', 'follow_up'];
        $defaultWorkflowFilter = 'all';
        $workflowFilter = in_array($request->input('workflow'), $allowedWorkflowFilters, true)
            ? $request->input('workflow')
            : $defaultWorkflowFilter;
        $search = trim((string) $request->input('search', ''));
        $visibleQuery = SuratMasuk::visibleTo($user);
        $notificationYear = now('Asia/Jayapura')->year;

        if ($hasDelegationFilter) {
            $currentYearVisibleQuery = (clone $visibleQuery)->forLetterYear($notificationYear);
            $workflowCounts = [
                'all' => (clone $currentYearVisibleQuery)->count(),
                'direct' => $this->applyDelegationScopeFilter(clone $currentYearVisibleQuery, $user, 'direct')->count(),
                'delegated' => $this->applyDelegationScopeFilter(clone $currentYearVisibleQuery, $user, 'delegated')->count(),
            ];
        } else {
            $workflowCounts = [
                'disposition' => $this->applyNeedsDispositionFilter(
                    (clone $visibleQuery)->forLetterYear($notificationYear),
                    $user
                )->count(),
                'follow_up' => $this->applyNeedsFollowUpFilter(
                    (clone $visibleQuery)->forLetterYear($notificationYear),
                    $user
                )->count(),
            ];
        }

        $suratQuery = clone $visibleQuery;
        if ($hasDelegationFilter) {
            $suratQuery = $this->applyDelegationScopeFilter($suratQuery, $user, $workflowFilter);
        } elseif ($workflowFilter === 'disposition') {
            $suratQuery = $this->applyNeedsDispositionFilter(
                $suratQuery->forLetterYear($notificationYear),
                $user
            );
        } elseif ($workflowFilter === 'follow_up') {
            $suratQuery = $this->applyNeedsFollowUpFilter(
                $suratQuery->forLetterYear($notificationYear),
                $user
            );
        }

        if ($search !== '') {
            $suratQuery = $this->applySearchFilter($suratQuery, $search);
        }

        $suratMasuk = $suratQuery
            ->with('klasifikasiKode', 'kategoriSurat', 'creator', 'agendaPimpinan.recipients', 'virtualMeeting.participants', 'disposisis.dariUser', 'disposisis.kepadaUser.jabatan', 'disposisis.kepadaJabatan.users', 'disposisis.dokumentasis')
            ->orderBy('created_at', 'desc')
            ->paginate(25)
            ->withQueryString();
        $klasifikasiKodes = $this->getKlasifikasiHuruf();
        $kategoriSurats = KategoriSurat::where('aktif', true)->orderBy('kode')->get();
        $petunjukOptions = $this->getPetunjukOptions();
        $virtualMeetingUsers = User::with('jabatan')->active()->ordered()->get();
        $delegationFilterLabel = 'Sebagai ' . $user->activeJabatanDelegations
            ->pluck('delegation_type')
            ->filter()
            ->map(function ($type) {
                return strtoupper((string) $type);
            })
            ->unique()
            ->implode(' / ');
        $suratHistories = $suratMasuk->getCollection()->mapWithKeys(function ($surat) use ($user) {
            $items = $surat->disposisis
                ->sortByDesc('created_at')
                ->values()
                ->map(function ($disposisi) use ($user) {
                    $assignmentContext = $disposisi->assignmentContextFor($user);

                    return [
                        'tipe_badge' => $disposisi->tipe_badge,
                        'status_badge' => $disposisi->status_badge,
                        'dari' => optional($disposisi->dariUser)->name,
                        'kepada' => optional($disposisi->kepadaUser)->name,
                        'jabatan' => optional($disposisi->kepadaJabatan)->nama,
                        'petunjuk' => $disposisi->petunjuk,
                        'catatan' => $disposisi->catatan,
                        'catatan_tindak_lanjut' => $disposisi->catatan_tindak_lanjut,
                        'tautan_tindak_lanjut' => $disposisi->tautan_tindak_lanjut,
                        'dokumentasi' => $disposisi->dokumentasis->map(function ($dokumentasi) {
                            return [
                                'nama' => $dokumentasi->original_name,
                                'ukuran' => $dokumentasi->formatted_size,
                                'preview_url' => route('disposisi.dokumentasi.preview', $dokumentasi),
                                'download_url' => route('disposisi.dokumentasi.download', $dokumentasi),
                            ];
                        })->values(),
                        'priority_badge' => $disposisi->priority_badge,
                        'target_label' => $disposisi->target_label,
                        'waktu' => $disposisi->created_at->format('d/m/Y H:i'),
                        'waktu_human' => $disposisi->created_at->diffForHumans(),
                        'assignment_context' => $assignmentContext,
                    ];
                });

            return [$surat->id => $items];
        });

        if ($request->ajax()) {
            return response()->json([
                'html' => view('surat-masuk._list', compact('suratMasuk'))->render(),
                'histories' => $suratHistories->all(),
                'workflow' => $workflowFilter,
                'search' => $search,
            ]);
        }

        return view('surat-masuk.index', compact(
            'suratMasuk',
            'klasifikasiKodes',
            'kategoriSurats',
            'petunjukOptions',
            'suratHistories',
            'virtualMeetingUsers',
            'workflowFilter',
            'workflowCounts',
            'hasDelegationFilter',
            'delegationFilterLabel',
            'notificationYear',
            'search'
        ));
    }

    public function printDispositionHistory(SuratMasuk $suratMasuk)
    {
        abort_unless(auth()->user()->canViewSuratMasuk($suratMasuk), 403);

        $latestDisposisi = $suratMasuk->disposisis()
            ->latest('created_at')
            ->latest('id')
            ->first();

        abort_if(!$latestDisposisi, 422, 'Surat belum memiliki disposisi.');

        // URL cetak riwayat lama tetap diarahkan ke lembar disposisi A4 agar
        // bookmark dan halaman yang masih tersimpan di cache tidak mencetak format lama.
        return redirect()->route('disposisi.print', $latestDisposisi);
    }

    public function sendReminders()
    {
        abort_unless(auth()->user()->canSendSuratMasukReminders(), 403);

        $now = now('Asia/Jayapura');
        $previousWeek = $now->copy()->subDays(7);
        $letters = SuratMasuk::whereIn('status', ['baru', 'didisposisi'])
            ->whereBetween('created_at', [$now->copy()->subDays(14), $now])
            ->with(['disposisis' => function ($query) {
                $query->latest('created_at')->latest('id');
            }])->get();

        $officers = User::active()->with('jabatan', 'activeJabatanDelegations.jabatan')
            ->orderBy('id')->get()->filter->canLogin()->keyBy('id');
        $turtIds = $officers->filter->isKasubagTurt()->pluck('id');
        $counts = [];
        foreach ($letters as $letter) {
            $recipients = $letter->status === 'baru'
                ? $turtIds
                : $this->pendingDispositionRecipients($letter, $officers);
            $week = $letter->created_at->lt($previousWeek) ? 'previous' : 'recent';

            foreach ($recipients as $id) {
                $counts[$id][$week] = ($counts[$id][$week] ?? 0) + 1;
            }
        }

        $sent = 0;
        $failed = 0;
        foreach ($counts as $id => $weeks) {
            if ($this->waService->notifySuratMasukWeeklyReminder($officers[$id], $weeks['recent'] ?? 0, $weeks['previous'] ?? 0)) {
                $sent++;
            } else {
                $failed++;
            }
        }

        $message = $counts
            ? "Pengingat WhatsApp berhasil untuk {$sent} pejabat. Belum terkirim untuk {$failed} pejabat."
            : 'Tidak ada surat tertunda dengan pejabat penerima aktif pada periode 14 hari terakhir.';

        return back()->with('surat_reminders', ['message' => $message, 'warning' => $failed > 0]);
    }

    private function pendingDispositionRecipients(SuratMasuk $letter, Collection $officers): Collection
    {
        $seen = [];
        $forwardedBy = [];
        $recipients = collect();

        // Newest first so a resolved or forwarded assignment supersedes old work.
        foreach ($letter->disposisis as $disposition) {
            $recipient = $officers->get($disposition->kepada_user_id);
            if (!$recipient && $disposition->kepada_jabatan_id) {
                $recipient = $officers->first(function (User $officer) use ($disposition) {
                    return in_array((int) $disposition->kepada_jabatan_id, array_map('intval', $officer->effectiveJabatanIds()), true);
                });
            }

            if ($recipient && !isset($seen[$recipient->id])) {
                $seen[$recipient->id] = true;
                if (!isset($forwardedBy[$recipient->id]) && in_array($disposition->status, ['pending', 'dibaca', 'diproses'], true)) {
                    $recipients->push($recipient->id);
                }
            }

            $forwardedBy[$disposition->dari_user_id] = true;
        }

        return $recipients;
    }

    protected function applyDelegationScopeFilter($query, User $user, $scope)
    {
        if ($scope === 'all') {
            return $query;
        }

        $delegatedJabatanIds = $user->activeJabatanDelegations
            ->pluck('jabatan_id')
            ->filter()
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values()
            ->all();

        if (empty($delegatedJabatanIds)) {
            return $scope === 'delegated' ? $query->whereRaw('1 = 0') : $query;
        }

        $definitiveUserIds = User::active()
            ->whereIn('jabatan_id', $delegatedJabatanIds)
            ->where('id', '!=', $user->id)
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();

        $delegatedTarget = function ($disposisiQuery) use ($delegatedJabatanIds, $definitiveUserIds, $user) {
            $disposisiQuery->where(function ($targetQuery) use ($delegatedJabatanIds, $definitiveUserIds, $user) {
                if (!empty($definitiveUserIds)) {
                    $targetQuery->whereIn('kepada_user_id', $definitiveUserIds);
                } else {
                    $targetQuery->whereRaw('1 = 0');
                }

                $targetQuery->orWhere(function ($jabatanTargetQuery) use ($delegatedJabatanIds, $user) {
                    $jabatanTargetQuery
                        ->whereIn('kepada_jabatan_id', $delegatedJabatanIds)
                        ->where(function ($recipientQuery) use ($user) {
                            $recipientQuery->whereNull('kepada_user_id')
                                ->orWhere('kepada_user_id', '!=', $user->id);
                        });
                });
            });
        };

        $directTarget = function ($disposisiQuery) use ($user) {
            $disposisiQuery->where('kepada_user_id', $user->id);
        };

        if ($scope === 'delegated') {
            return $query
                ->whereHas('disposisis', $delegatedTarget)
                ->whereDoesntHave('disposisis', $directTarget);
        }

        return $query->whereHas('disposisis', $directTarget);
    }

    protected function applySearchFilter($query, $search)
    {
        $like = '%' . $search . '%';

        return $query->where(function ($builder) use ($like) {
            $builder->where('nomor_surat', 'like', $like)
                ->orWhere('pengirim', 'like', $like)
                ->orWhere('perihal', 'like', $like)
                ->orWhere('status', 'like', $like)
                ->orWhere('sifat', 'like', $like)
                ->orWhere('tanggal_surat', 'like', $like)
                ->orWhere('created_at', 'like', $like)
                ->orWhereHas('creator', function ($creatorQuery) use ($like) {
                    $creatorQuery->where('name', 'like', $like);
                })
                ->orWhereHas('klasifikasiKode', function ($classificationQuery) use ($like) {
                    $classificationQuery->where('kode', 'like', $like)
                        ->orWhere('nama', 'like', $like);
                });
        });
    }

    protected function applyNeedsDispositionFilter($query, User $user)
    {
        if ($user->isSuperAdmin()) {
            return $query->where('status', '!=', 'selesai');
        }

        if (empty($user->targetDisposisiJabatanIds())) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($builder) use ($user) {
            if ($user->canManageInitialSuratMasuk()) {
                $builder->where('status', 'baru');
            }

            $method = $user->canManageInitialSuratMasuk() ? 'orWhere' : 'where';
            $builder->{$method}(function ($pendingQuery) use ($user) {
                $pendingQuery->where('status', 'didisposisi')
                    ->whereHas('disposisis', function ($disposisiQuery) use ($user) {
                        $disposisiQuery->where('status', 'pending')->addressedToUser($user);
                    });
            });
        });
    }

    protected function applyNeedsFollowUpFilter($query, User $user)
    {
        if (!$user->isSuperAdmin() && !$user->isKabagAtauKasubag()) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('status', 'didisposisi')
            ->whereHas('disposisis', function ($disposisiQuery) use ($user) {
                $disposisiQuery->where('status', 'pending')->addressedToUser($user);
            });
    }

    public function store(Request $request)
    {
        abort_unless(auth()->user()->canCreateSuratMasuk(), 403);

        $request->validate([
            'nomor_surat' => 'required|string|max:255',
            'opsi_pengirim' => 'required|in:' . implode(',', array_keys(SuratMasuk::SENDER_OPTIONS)),
            'klasifikasi_kode_id' => 'required_if:opsi_pengirim,mahkamah_agung,badilag|nullable|exists:klasifikasi_kodes,id',
            'kategori_surat_id' => 'nullable|exists:kategori_surats,id',
            'pengirim' => 'required|string|max:255',
            'perihal' => $request->boolean('pta_announcement') ? 'required|string|max:255' : 'required|string',
            'pta_announcement' => 'nullable|boolean',
            'tanggal_surat' => 'required|date',
            'sifat' => 'required|in:biasa,rahasia,sangat_rahasia',
            'file' => 'required|file|mimes:pdf,doc,docx,jpg,jpeg,png|max:10240',
            'agenda_pimpinan' => 'nullable|boolean',
            'agenda_tanggal_kegiatan' => 'required_if:agenda_pimpinan,1|nullable|date',
            'agenda_waktu' => 'required_if:agenda_pimpinan,1|nullable|date_format:H:i',
            'agenda_tempat' => 'required_if:agenda_pimpinan,1|nullable|string|max:255',
            'agenda_virtual' => 'nullable|boolean',
            'virtual_tanggal_kegiatan' => 'required_if:agenda_virtual,1|nullable|date',
            'virtual_waktu_mulai' => 'required_if:agenda_virtual,1|nullable|date_format:H:i',
            'virtual_waktu_selesai' => 'nullable|date_format:H:i|after:virtual_waktu_mulai',
            'virtual_zoom_link' => 'nullable|url|max:2000',
            'virtual_meeting_id' => 'nullable|string|max:255',
            'virtual_meeting_passcode' => 'nullable|string|max:255',
            'virtual_participant_ids' => 'required_if:agenda_virtual,1|nullable|array|min:1',
            'virtual_participant_ids.*' => 'exists:users,id',
        ]);

        $publication = $this->ptaPublicationDate($request);
        $sync = $this->syncKategoriDanKlasifikasi(
            $request->opsi_pengirim,
            $request->klasifikasi_kode_id,
            $request->kategori_surat_id
        );

        $filePath = $request->file('file')->store('surat-masuk', 'public');

        $agenda = null;
        $virtualMeeting = null;

        try {
            DB::beginTransaction();

            $suratMasuk = SuratMasuk::create([
                'nomor_surat' => $request->nomor_surat,
                'opsi_pengirim' => $request->opsi_pengirim === 'badilag' ? 'mahkamah_agung' : $request->opsi_pengirim,
                'pengirim_badilag' => $request->opsi_pengirim === 'badilag',
                'pta_announcement_at' => $publication,
                'klasifikasi_kode_id' => $sync['klasifikasi_kode_id'],
                'kategori_surat_id' => $sync['kategori_surat_id'],
                'pengirim' => $request->pengirim,
                'perihal' => $request->perihal,
                'tanggal_surat' => $request->tanggal_surat,
                'sifat' => $request->sifat,
                'file_path' => $filePath,
                'status' => 'baru',
                'created_by' => auth()->id(),
            ]);

            if ($request->boolean('agenda_pimpinan')) {
                $agenda = $this->createAgendaPimpinanFromSuratMasuk($suratMasuk, $request);
            }

            if ($request->boolean('agenda_virtual')) {
                $virtualMeeting = $this->createVirtualMeetingFromSuratMasuk($suratMasuk, $request);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Storage::disk('public')->delete($filePath);
            throw $e;
        }

        $ptaSynced = $publication ? app(PtaAnnouncementClient::class)->sync($suratMasuk->id) : null;

        $this->notifyIncomingLetterRecipients($suratMasuk);

        if ($agenda) {
            $this->notifyProtokolerAgendaPimpinan($agenda);
        }

        if ($virtualMeeting) {
            $this->waService->notifyVirtualMeetingParticipants($virtualMeeting->load('participants.jabatan'));
        }

        $createdItems = array_filter([
            $agenda ? 'agenda pimpinan' : null,
            $virtualMeeting ? 'agenda virtual' : null,
        ]);

        return $this->savedResponse(
            $createdItems
                ? 'Surat masuk dan ' . implode(' serta ', $createdItems) . ' berhasil disimpan.'
                : 'Surat masuk berhasil disimpan.',
            $ptaSynced,
            (bool) $publication
        );
    }

    protected function notifyIncomingLetterRecipients(SuratMasuk $suratMasuk)
    {
        $recipients = User::active()
            ->where(function ($query) {
                $query->whereHas('roles', function ($roleQuery) {
                    $roleQuery->where('name', 'admin_surat');
                })->orWhereHas('jabatan', function ($jabatanQuery) {
                    $jabatanQuery->where('kode', 'KASUBAG_TURT');
                })->orWhereHas('activeJabatanDelegations.jabatan', function ($jabatanQuery) {
                    $jabatanQuery->where('kode', 'KASUBAG_TURT');
                });
            })
            ->get()
            ->unique('id');

        foreach ($recipients as $recipient) {
            $this->waService->notifySuratMasuk($suratMasuk, $recipient);
        }
    }

    public function show(SuratMasuk $suratMasuk)
    {
        $suratMasuk->load('klasifikasiKode', 'kategoriSurat', 'creator', 'agendaPimpinan.recipients', 'virtualMeeting.participants', 'disposisis.dariUser', 'disposisis.kepadaUser.jabatan', 'disposisis.kepadaJabatan.users', 'disposisis.dokumentasis');

        $user = auth()->user();
        $user->loadMissing('jabatan', 'activeJabatanDelegations.jabatan');
        abort_unless($user->canViewSuratMasuk($suratMasuk), 403);

        $suratMasuk->disposisis()
            ->addressedToUser($user)
            ->whereNull('read_at')
            ->update(['read_at' => now('Asia/Jayapura')]);

        $canDisposisi = $user->canForwardSuratMasuk($suratMasuk);
        $targetDisposisi = [];
        $showPetunjuk = $user->requiresPetunjukDisposisi();
        $canNaikanSurat = $user->canNaikanSuratMasuk();
        $canEdit = $user->canEditSuratMasuk($suratMasuk);
        $canDelete = $user->canDeleteSuratMasuk($suratMasuk);
        $assignmentContext = $suratMasuk->assignmentContextFor($user);
        $requiresKasubagTurtFollowUp = $suratMasuk->isAwaitingKasubagTurtFollowUp();

        if ($canDisposisi) {
            $targetIds = $user->targetDisposisiJabatanIds();
            if (!empty($targetIds)) {
                $targetDisposisi = \App\Jabatan::whereIn('id', $targetIds)->with('users')->get();
            }
        }

        $petunjukOptions = $this->getPetunjukOptions();

        return view('surat-masuk.show', compact(
            'suratMasuk',
            'canDisposisi',
            'targetDisposisi',
            'petunjukOptions',
            'showPetunjuk',
            'canNaikanSurat',
            'canEdit',
            'canDelete',
            'assignmentContext',
            'requiresKasubagTurtFollowUp'
        ));
    }

    public function getKlasifikasi()
    {
        $klasifikasi = $this->getKlasifikasiHuruf()->map(function ($item) {
            return [
                'id' => $item->id,
                'kode' => $item->kode,
                'nama' => $item->nama,
            ];
        })->values();

        return response()->json($klasifikasi);
    }

    protected function getKlasifikasiHuruf()
    {
        return KlasifikasiKode::where('tipe', 'klasifikasi')
            ->orderBy('kode')
            ->get()
            ->filter(function ($item) {
                return (bool) preg_match('/[A-Za-z]/', (string) $item->kode);
            })
            ->values();
    }

    protected function getPetunjukOptions()
    {
        return collect(Disposisi::getPetunjukOptions());
    }

    protected function createAgendaPimpinanFromSuratMasuk(SuratMasuk $suratMasuk, Request $request)
    {
        return AgendaPimpinan::create([
            'surat_masuk_id' => $suratMasuk->id,
            'tanggal_kegiatan' => $request->agenda_tanggal_kegiatan,
            'judul_agenda' => $suratMasuk->perihal,
            'tempat' => $request->agenda_tempat,
            'waktu' => $request->agenda_waktu,
            'nomor_naskah_dinas' => $suratMasuk->nomor_surat,
            'lampiran_link' => route('surat-masuk.preview', $suratMasuk),
            'catatan' => 'Agenda dibuat otomatis dari input Surat Masuk.',
            'created_by' => auth()->id(),
            'updated_by' => auth()->id(),
        ]);
    }

    protected function notifyProtokolerAgendaPimpinan(AgendaPimpinan $agenda)
    {
        $protokolerUsers = User::whereHas('roles', function ($query) {
            $query->where('name', 'protokoler');
        })->active()->get();

        $agenda->loadMissing('suratMasuk');

        foreach ($protokolerUsers as $protokoler) {
            $this->waService->notifyAgendaPimpinanCreatedForProtokoler($agenda, $protokoler);
        }
    }

    protected function createVirtualMeetingFromSuratMasuk(SuratMasuk $suratMasuk, Request $request)
    {
        $meeting = VirtualMeeting::create([
            'surat_masuk_id' => $suratMasuk->id,
            'judul' => $suratMasuk->perihal,
            'tanggal_kegiatan' => $request->virtual_tanggal_kegiatan,
            'waktu_mulai' => $request->virtual_waktu_mulai,
            'waktu_selesai' => $request->virtual_waktu_selesai,
            'zoom_link' => $request->virtual_zoom_link,
            'meeting_id' => $request->virtual_meeting_id,
            'meeting_passcode' => $request->virtual_meeting_passcode,
            'catatan' => 'Agenda virtual dibuat otomatis dari Surat Masuk ' . $suratMasuk->nomor_surat . '.',
            'created_by' => auth()->id(),
            'updated_by' => auth()->id(),
        ]);

        $participants = User::whereIn('id', array_unique((array) $request->virtual_participant_ids))
            ->active()
            ->ordered()
            ->get();
        $syncData = [];
        foreach ($participants as $index => $participant) {
            $syncData[$participant->id] = ['urutan' => $index + 1];
        }
        $meeting->participants()->sync($syncData);

        return $meeting;
    }

    public function update(Request $request, SuratMasuk $suratMasuk)
    {
        if (!auth()->user()->canEditSuratMasuk($suratMasuk)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengedit surat ini.',
            ], 403);
        }

        $request->validate([
            'nomor_surat' => 'required|string|max:255',
            'opsi_pengirim' => 'required|in:' . implode(',', array_keys(SuratMasuk::SENDER_OPTIONS)),
            'klasifikasi_kode_id' => 'required_if:opsi_pengirim,mahkamah_agung,badilag|nullable|exists:klasifikasi_kodes,id',
            'kategori_surat_id' => 'nullable|exists:kategori_surats,id',
            'pengirim' => 'required|string|max:255',
            'perihal' => $request->boolean('pta_announcement') ? 'required|string|max:255' : 'required|string',
            'pta_announcement' => 'nullable|boolean',
            'tanggal_surat' => 'required|date',
            'sifat' => 'required|in:biasa,rahasia,sangat_rahasia',
            'file' => 'nullable|file|mimes:pdf,doc,docx,jpg,jpeg,png|max:10240',
        ]);

        $sync = $this->syncKategoriDanKlasifikasi(
            $request->opsi_pengirim,
            $request->klasifikasi_kode_id,
            $request->kategori_surat_id
        );

        $data = [
            'nomor_surat' => $request->nomor_surat,
            'opsi_pengirim' => $request->opsi_pengirim === 'badilag' ? 'mahkamah_agung' : $request->opsi_pengirim,
            'pengirim_badilag' => $request->opsi_pengirim === 'badilag',
            'pta_announcement_at' => $this->ptaPublicationDate($request, $suratMasuk),
            'klasifikasi_kode_id' => $sync['klasifikasi_kode_id'],
            'kategori_surat_id' => $sync['kategori_surat_id'],
            'pengirim' => $request->pengirim,
            'perihal' => $request->perihal,
            'tanggal_surat' => $request->tanggal_surat,
            'sifat' => $request->sifat,
        ];

        if ($request->hasFile('file')) {
            if ($suratMasuk->file_path) {
                Storage::disk('public')->delete($suratMasuk->file_path);
            }
            $data['file_path'] = $request->file('file')->store('surat-masuk', 'public');
        }

        $syncPta = $suratMasuk->pta_announcement_at || $data['pta_announcement_at'];
        $suratMasuk->update($data);
        $suratMasuk->agendaPimpinan()->update([
            'judul_agenda' => $suratMasuk->perihal,
            'nomor_naskah_dinas' => $suratMasuk->nomor_surat,
            'updated_by' => auth()->id(),
        ]);
        $suratMasuk->virtualMeeting()->update([
            'judul' => $suratMasuk->perihal,
            'updated_by' => auth()->id(),
        ]);

        return $this->savedResponse(
            'Surat masuk berhasil diperbarui.',
            $syncPta ? app(PtaAnnouncementClient::class)->sync($suratMasuk->id) : null,
            (bool) $data['pta_announcement_at']
        );
    }

    public function destroy(SuratMasuk $suratMasuk)
    {
        if (!auth()->user()->canDeleteSuratMasuk($suratMasuk)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk menghapus surat ini.',
            ], 403);
        }

        if ($suratMasuk->file_path) {
            Storage::disk('public')->delete($suratMasuk->file_path);
        }

        $syncPta = (bool) $suratMasuk->pta_announcement_at;
        DB::transaction(function () use ($suratMasuk) {
            $suratMasuk->agendaPimpinan()->delete();
            $suratMasuk->virtualMeeting()->delete();
            $suratMasuk->disposisis()->delete();
            $suratMasuk->delete();
        });

        return $this->savedResponse(
            'Surat masuk berhasil dihapus.',
            $syncPta ? app(PtaAnnouncementClient::class)->sync($suratMasuk->id) : null
        );
    }

    private function savedResponse(string $message, ?bool $ptaSynced, bool $publishing = false)
    {
        if ($ptaSynced === true) {
            $message .= $publishing
                ? ' Pengumuman sudah terbit di web PTA.'
                : ' Pengumuman sudah ditarik dari web PTA.';
        } elseif ($ptaSynced === false) {
            $message .= ' Web PTA belum mengonfirmasi perubahan pengumuman. Periksa hasil sinkronisasi.';
        }

        if ($ptaSynced !== null) {
            session()->flash('pta_announcement_result', ['success' => $ptaSynced, 'message' => $message]);
        }

        return response()->json(['success' => true, 'message' => $message, 'pta_synced' => $ptaSynced]);
    }

    public function previewFile(SuratMasuk $suratMasuk)
    {
        abort_unless(auth()->user()->canViewSuratMasuk($suratMasuk), 403);

        if (!$suratMasuk->file_path) {
            abort(404, 'File tidak ditemukan.');
        }
        return $this->documentPreviewService->streamPublicFile(
            $suratMasuk->file_path,
            DocumentFilename::letterTitle($suratMasuk->nomor_surat, $suratMasuk->perihal),
            route('surat-masuk.download', $suratMasuk)
        );
    }

    public function downloadFile(SuratMasuk $suratMasuk)
    {
        abort_unless(auth()->user()->canViewSuratMasuk($suratMasuk), 403);

        $extension = pathinfo((string) $suratMasuk->file_path, PATHINFO_EXTENSION);

        return Storage::disk('public')->download(
            $suratMasuk->file_path,
            DocumentFilename::fromLetter($suratMasuk->nomor_surat, $suratMasuk->perihal, $extension)
        );
    }

    private function ptaPublicationDate(Request $request, ?SuratMasuk $suratMasuk = null)
    {
        if (!$request->boolean('pta_announcement')) {
            return null;
        }

        if ($request->sifat !== 'biasa') {
            throw ValidationException::withMessages([
                'pta_announcement' => 'Hanya surat bersifat Biasa yang boleh dipublikasikan.',
            ]);
        }

        return ($suratMasuk->pta_announcement_at ?? null) ?: now();
    }

    protected function syncKategoriDanKlasifikasi($opsiPengirim, $klasifikasiId, $kategoriId)
    {
        $klasifikasi = $this->findKlasifikasiHuruf($klasifikasiId);
        $kategori = $kategoriId ? KategoriSurat::find($kategoriId) : null;

        if ($opsiPengirim === 'non_mahkamah_agung') {
            return [
                'klasifikasi_kode_id' => null,
                'kategori_surat_id' => null,
            ];
        }

        if ($klasifikasi) {
            $kategori = $this->findKategoriByKode($klasifikasi->kode) ?: $kategori;
        } elseif ($kategori) {
            $klasifikasi = $this->findKlasifikasiByKode($kategori->kode);
        }

        return [
            'klasifikasi_kode_id' => optional($klasifikasi)->id,
            'kategori_surat_id' => optional($kategori)->id,
        ];
    }

    protected function findKlasifikasiHuruf($id)
    {
        if (!$id) {
            return null;
        }

        $klasifikasi = KlasifikasiKode::where('tipe', 'klasifikasi')->where('id', $id)->first();

        if (!$klasifikasi || !preg_match('/[A-Za-z]/', (string) $klasifikasi->kode)) {
            return null;
        }

        return $klasifikasi;
    }

    protected function findKlasifikasiByKode($kode)
    {
        if (!$kode) {
            return null;
        }

        return KlasifikasiKode::where('tipe', 'klasifikasi')
            ->whereRaw('UPPER(kode) = ?', [strtoupper(trim((string) $kode))])
            ->first();
    }

    protected function findKategoriByKode($kode)
    {
        if (!$kode) {
            return null;
        }

        return KategoriSurat::whereRaw('UPPER(kode) = ?', [strtoupper(trim((string) $kode))])->first();
    }
}
