@extends('layouts.app', ['title' => 'Daftar Tugas Saya', 'subtitle' => 'Pemantauan lokasi otomatis dan status penugasan harian'])

@section('content')
<div class="max-w-xl mx-auto space-y-4 pb-4">
    <div class="glass p-1.5 grid grid-cols-3 gap-1.5">
        @foreach(['today' => 'Hari Ini', 'upcoming' => 'Akan Datang', 'history' => 'Riwayat'] as $sk => $sl)
            <a href="{{ route('pwa.tasks.index', ['scope' => $sk]) }}"
               class="min-h-11 flex items-center justify-center rounded-xl text-xs font-extrabold transition {{ $scope === $sk ? 'bg-orange-500 text-white shadow' : 'text-slate-600 hover:text-slate-900' }}">
                {{ $sl }}
            </a>
        @endforeach
    </div>

    @if($scope === 'today' && $tasks->total() > 0)
        <div class="glass p-3.5 border border-orange-300 bg-orange-50/40 flex items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="text-xs font-extrabold text-slate-900">Pelaporan Wajib Akhir Hari</div>
                <p class="text-[11px] text-slate-600">Tidak perlu klik mulai tugas. Laporkan hasil seluruh tugas sore ini.</p>
            </div>
            <a href="{{ route('pwa.eod.show') }}" class="btn btn-primary btn-sm min-h-11 px-3.5 text-xs flex-none">
                Lapor Hari Ini
            </a>
        </div>
    @endif

    <div class="space-y-3">
        @forelse($tasks as $t)
            <a href="{{ route('pwa.tasks.show', $t) }}" class="block glass glass-hover p-4 space-y-2">
                <div class="flex items-center justify-between gap-2 flex-wrap">
                    <div class="flex items-center gap-1.5 flex-wrap">
                        <span class="badge {{ $t->statusBadge() }}">{{ $t->statusLabel() }}</span>
                        @if($t->auto_checkin_at)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-300">
                                Auto Check-In {{ $t->auto_checkin_at->format('H:i') }}
                            </span>
                        @endif
                    </div>
                    <span class="text-xs font-mono text-slate-500">{{ $t->assigned_date->format('d/m/Y') }} &bull; {{ $t->startTimeShort() }}</span>
                </div>
                <div class="font-extrabold text-slate-900 text-sm sm:text-base">{{ $t->title }}</div>
                <div class="flex items-center justify-between text-xs text-slate-600 gap-2">
                    <span class="inline-flex items-center gap-1 truncate">
                        <x-icon name="pin" class="w-3.5 h-3.5 text-orange-600 flex-none" />
                        <span class="truncate">{{ $t->outlet?->name }}</span>
                    </span>
                    <span class="inline-flex items-center gap-1 flex-none font-mono">
                        <x-icon name="clock" class="w-3.5 h-3.5 text-slate-500 flex-none" />
                        <span>{{ $t->actual_duration_minutes !== null ? $t->actual_duration_minutes.' / '.$t->estimated_duration_minutes.' mnt' : 'SLA '.$t->estimated_duration_minutes.' mnt' }}</span>
                    </span>
                </div>
            </a>
        @empty
            <div class="glass p-8 text-center text-xs text-slate-500">
                Tidak ada daftar tugas pada tab ini.
            </div>
        @endforelse
    </div>

    <div>{{ $tasks->links() }}</div>
</div>
@endsection
