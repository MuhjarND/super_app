<?php

return [
    'catalog' => [
        'dashboard' => ['name' => 'Dashboard', 'description' => 'Ringkasan utama aplikasi.', 'icon' => 'fas fa-th-large', 'mobile' => 'dashboard', 'routes' => ['dashboard', 'home']],
        'leadership' => ['name' => 'Dashboard Pimpinan', 'description' => 'Ringkasan monitoring untuk pimpinan.', 'icon' => 'fas fa-user-tie', 'routes' => ['dashboard.leadership']],
        'action_center' => ['name' => 'Tindak Lanjut Terpadu', 'description' => 'Inbox kerja dan tindak lanjut lintas modul.', 'icon' => 'fas fa-tasks', 'mobile' => 'action', 'prefixes' => ['action-center.']],
        'calendar' => ['name' => 'Kalender Terpadu', 'description' => 'Kalender kerja lintas modul.', 'icon' => 'far fa-calendar-alt', 'mobile' => 'calendar', 'prefixes' => ['calendar.integrated.']],
        'todo_list' => ['name' => 'Todo List', 'description' => 'Tugas, matriks rencana kerja, dan PKP bulanan.', 'icon' => 'fas fa-clipboard-list', 'mobile' => 'todo-list', 'prefixes' => ['todo-list.']],
        'short_links' => ['name' => 'Shorten Link', 'description' => 'Tautan pendek yang dapat diberi nama sendiri.', 'icon' => 'fas fa-link', 'prefixes' => ['short-links.']],
        'approval' => ['name' => 'Approval', 'description' => 'Pusat persetujuan dan riwayat keputusan.', 'icon' => 'fas fa-check-double', 'mobile' => 'approval', 'prefixes' => ['approval.']],
        'persuratan' => ['name' => 'Persuratan', 'description' => 'Surat masuk, surat keluar, disposisi, template, dan kategori surat.', 'icon' => 'fas fa-envelope-open-text', 'mobile' => 'persuratan', 'routes' => ['admin.legacy-persuratan.sync'], 'prefixes' => ['surat-masuk.', 'surat-keluar.', 'surat-template.', 'disposisi.', 'api.disposisi.', 'api.klasifikasi', 'admin.kategori-surats.']],
        'rapat' => ['name' => 'Rapat / Agenda', 'description' => 'Rapat, agenda pimpinan, notulensi, virtual meeting, kategori rapat, dan dasar hukum.', 'icon' => 'fas fa-users', 'mobile' => 'rapat', 'prefixes' => ['rapat.', 'admin.kategori-rapats.', 'admin.dasar-hukums.']],
        'cuti' => ['name' => 'Cuti', 'description' => 'Pengajuan, approval, saldo, dan laporan cuti.', 'icon' => 'fas fa-calendar-check', 'mobile' => 'cuti', 'prefixes' => ['cuti.']],
        'inventory' => ['name' => 'Perawatan Alat dan Mesin', 'description' => 'Inventaris, jadwal, transaksi, dan laporan perawatan.', 'icon' => 'fas fa-tools', 'mobile' => 'perawatan', 'prefixes' => ['perawatan-alat-mesin.']],
        'supply' => ['name' => 'Persediaan', 'description' => 'Pengajuan dan distribusi barang persediaan.', 'icon' => 'fas fa-warehouse', 'mobile' => 'persediaan', 'prefixes' => ['persediaan.']],
        'library' => ['name' => 'Perpustakaan', 'description' => 'Koleksi, anggota, sirkulasi, dan laporan perpustakaan.', 'icon' => 'fas fa-book-reader', 'mobile' => 'perpustakaan', 'prefixes' => ['library.']],
        'progress_zi' => ['name' => 'Progress ZI', 'description' => 'Monitoring kegiatan dan rekapan Zona Integritas.', 'icon' => 'fas fa-chart-line', 'mobile' => 'zi', 'prefixes' => ['progress-zi.']],
        'archive' => ['name' => 'Arsip', 'description' => 'Pusat arsip dokumen lintas modul.', 'icon' => 'far fa-folder-open', 'mobile' => 'arsip', 'prefixes' => ['arsip.']],
        'audit_trail' => ['name' => 'Audit Trail', 'description' => 'Riwayat aktivitas dan perubahan data.', 'icon' => 'fas fa-history', 'prefixes' => ['audit-trail.']],
        'master_data' => [
            'name' => 'Administrasi Pengguna',
            'description' => 'Pengaturan user, jabatan, dan unit kerja lintas modul.',
            'icon' => 'fas fa-database',
            'mobile' => 'master-data',
            'prefixes' => ['admin.'],
        ],
    ],
];
