{{-- UTC fallback text; public/js/time.js replaces it with browser-local time and puts UTC into the title. --}}
<time class="js-time text-nowrap" datetime="{{ $at->copy()->utc()->toIso8601String() }}" title="{{ $at->copy()->utc()->format('Y.m.d H:i:s') }} UTC">{{ $at->copy()->utc()->format('Y.m.d H:i:s') }} UTC</time>
