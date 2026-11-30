@props([
    'kunci' => null,
    'pesan' => null,
])

{{--
    Pemberitahuan bahwa rapor kelas sudah dikunci (final), sehingga form hanya bisa dilihat.
    Penolakan sebenarnya tetap dilakukan di server lewat KunciRaporService.
--}}
@if ($kunci)
    <div {{ $attributes->merge(['class' => 'mb-4 flex items-start gap-2 rounded-2xl bg-sky-50 p-4 text-sm text-sky-900 dark:bg-sky-900/30 dark:text-sky-100']) }}
        role="status">
        <i class="fas fa-lock mt-0.5" aria-hidden="true"></i>
        <div>
            <p class="font-semibold">{{ __('Rapor kelas ini sudah dikunci (final).') }}</p>
            <p class="text-xs">
                {{ $pesan ?? __('Data hanya bisa dilihat. Minta admin membuka kunci bila ada yang perlu diubah.') }}
                @if ($kunci->dikunci_pada)
                    <span class="block opacity-80">
                        {{ __('Dikunci :oleh pada :waktu.', [
                            'oleh' => $kunci->pengunci?->name ? __('oleh :nama', ['nama' => $kunci->pengunci->name]) : '',
                            'waktu' => $kunci->dikunci_pada->translatedFormat('d F Y H:i'),
                        ]) }}
                    </span>
                @endif
            </p>
        </div>
    </div>
@endif
