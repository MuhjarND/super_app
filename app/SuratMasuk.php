<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class SuratMasuk extends Model
{
    public const SENDER_OPTIONS = [
        'mahkamah_agung' => 'Mahkamah Agung',
        'badilag' => 'Badilag',
        'non_mahkamah_agung' => 'Non Mahkamah Agung',
    ];

    protected $fillable = [
        'legacy_source_id',
        'nomor_surat',
        'opsi_pengirim',
        'pengirim_badilag',
        'pta_announcement_at',
        'klasifikasi_kode_id',
        'kategori_surat_id',
        'pengirim',
        'perihal',
        'tanggal_surat',
        'sifat',
        'file_path',
        'status',
        'created_by'
    ];

    protected $dates = ['tanggal_surat', 'pta_announcement_at'];

    public function getJenisPengirimAttribute()
    {
        return $this->opsi_pengirim === 'mahkamah_agung' && $this->pengirim_badilag
            ? 'badilag'
            : $this->opsi_pengirim;
    }

    public function getLabelJenisPengirimAttribute()
    {
        return self::SENDER_OPTIONS[$this->jenis_pengirim] ?? '-';
    }

    public function ptaAnnouncementPayload(): ?array
    {
        if ($this->sifat !== 'biasa' || !$this->pta_announcement_at) {
            return null;
        }

        return [
            'title' => trim($this->perihal),
            'sender_type' => $this->jenis_pengirim,
            'published_at' => $this->pta_announcement_at->toIso8601String(),
        ];
    }

    public function getPublicShareUrlAttribute()
    {
        return app(\App\Services\DocumentShareLinkService::class)->incomingUrl($this);
    }

    public function scopeForLetterYear($query, $year = null)
    {
        $year = $year ?: now('Asia/Jayapura')->year;

        return $query->whereYear('tanggal_surat', $year);
    }

    public function scopeVisibleTo($query, $user)
    {
        if (!$user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin() || $user->canManageInitialSuratMasuk()) {
            return $query;
        }

        return $query->where(function ($builder) use ($user) {
            $builder->where('created_by', $user->id);

            $builder->orWhereHas('disposisis', function ($disposisiQuery) use ($user) {
                $disposisiQuery->involvingUser($user);
            });

            if ($user->canManageAgendaPimpinanParticipants()) {
                $builder->orWhereHas('agendaPimpinan');
            } else {
                $builder->orWhereHas('agendaPimpinan.recipients', function ($recipientQuery) use ($user) {
                    $recipientQuery->where('users.id', $user->id);
                });
            }

            if ($user->canManageVirtualMeetings()) {
                $builder->orWhereHas('virtualMeeting');
            } else {
                $builder->orWhereHas('virtualMeeting.participants', function ($participantQuery) use ($user) {
                    $participantQuery->where('users.id', $user->id);
                });
            }
        });
    }

    public function isAgendaRelatedTo(User $user)
    {
        if ($this->isAgendaPimpinanRelatedTo($user)) {
            return true;
        }

        return $this->isVirtualMeetingRelatedTo($user);
    }

    protected function isAgendaPimpinanRelatedTo(User $user)
    {
        if ($this->relationLoaded('agendaPimpinan')) {
            $agenda = $this->agendaPimpinan;
            if (!$agenda) {
                return false;
            }

            if ($user->canManageAgendaPimpinanParticipants()) {
                return true;
            }

            if ($agenda->relationLoaded('recipients')) {
                return $agenda->recipients->contains('id', $user->id);
            }

            return $agenda->recipients()->where('users.id', $user->id)->exists();
        }

        $query = $this->agendaPimpinan();
        if ($user->canManageAgendaPimpinanParticipants()) {
            return $query->exists();
        }

        return $query
            ->whereHas('recipients', function ($recipientQuery) use ($user) {
                $recipientQuery->where('users.id', $user->id);
            })
            ->exists();
    }

    protected function isVirtualMeetingRelatedTo(User $user)
    {
        if ($this->relationLoaded('virtualMeeting')) {
            $meeting = $this->virtualMeeting;
            if (!$meeting) {
                return false;
            }

            if ($user->canManageVirtualMeetings()) {
                return true;
            }

            if ($meeting->relationLoaded('participants')) {
                return $meeting->participants->contains('id', $user->id);
            }

            return $meeting->participants()->where('users.id', $user->id)->exists();
        }

        $query = $this->virtualMeeting();
        if ($user->canManageVirtualMeetings()) {
            return $query->exists();
        }

        return $query
            ->whereHas('participants', function ($participantQuery) use ($user) {
                $participantQuery->where('users.id', $user->id);
            })
            ->exists();
    }

    public function klasifikasiKode()
    {
        return $this->belongsTo(KlasifikasiKode::class, 'klasifikasi_kode_id');
    }

    public function kategoriSurat()
    {
        return $this->belongsTo(KategoriSurat::class, 'kategori_surat_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function disposisis()
    {
        return $this->hasMany(Disposisi::class, 'surat_masuk_id');
    }

    public function readReceipts()
    {
        return $this->hasMany(SuratMasukRead::class, 'surat_masuk_id');
    }

    public function latestDisposisi()
    {
        return $this->hasOne(Disposisi::class, 'surat_masuk_id')->latest();
    }

    public function isAwaitingKasubagTurtFollowUp()
    {
        if ($this->status !== 'didisposisi') {
            return false;
        }

        if ($this->relationLoaded('disposisis')) {
            return $this->disposisis->contains(function ($disposisi) {
                if ($disposisi->status !== 'pending') {
                    return false;
                }

                $targetJabatan = $disposisi->kepadaJabatan
                    ?: optional($disposisi->kepadaUser)->jabatan;

                return optional($targetJabatan)->kode === 'KASUBAG_TURT';
            });
        }

        return $this->disposisis()
            ->where('status', 'pending')
            ->where(function ($query) {
                $query->whereHas('kepadaJabatan', function ($jabatanQuery) {
                    $jabatanQuery->where('kode', 'KASUBAG_TURT');
                })->orWhereHas('kepadaUser.jabatan', function ($jabatanQuery) {
                    $jabatanQuery->where('kode', 'KASUBAG_TURT');
                });
            })
            ->exists();
    }

    public function agendaPimpinan()
    {
        return $this->hasOne(AgendaPimpinan::class, 'surat_masuk_id');
    }

    public function virtualMeeting()
    {
        return $this->hasOne(VirtualMeeting::class, 'surat_masuk_id');
    }

    public function assignmentContextFor(User $user)
    {
        $disposisis = $this->relationLoaded('disposisis')
            ? $this->disposisis
            : $this->disposisis()
                ->with('kepadaUser.jabatan', 'kepadaJabatan.users')
                ->get();

        $disposisi = $disposisis
            ->filter(function ($item) use ($user) {
                return $item->isAddressedTo($user);
            })
            ->sortByDesc('created_at')
            ->first();

        return $disposisi ? $disposisi->assignmentContextFor($user) : null;
    }

    public function getNomorSuratLengkapAttribute()
    {
        $klasifikasi = $this->klasifikasiKode ? $this->klasifikasiKode->kode . ' / ' : '';
        return $klasifikasi . $this->nomor_surat;
    }

    public function getPengirimLengkapAttribute()
    {
        return $this->label_jenis_pengirim . ' - ' . $this->pengirim;
    }

    public function getStatusBadgeAttribute()
    {
        switch ($this->status) {
            case 'baru':
                return '<span class="badge badge-danger">Baru</span>';
            case 'didisposisi':
                return '<span class="badge badge-warning">Didisposisi</span>';
            case 'selesai':
                return '<span class="badge badge-success">Selesai</span>';
            default:
                return '<span class="badge badge-secondary">' . $this->status . '</span>';
        }
    }
}
