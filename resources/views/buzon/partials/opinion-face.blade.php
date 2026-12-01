<span class="buzon-opinion-face buzon-opinion-face-{{ $faceValue }}" aria-hidden="true">
    <svg viewBox="0 0 48 48" width="44" height="44" focusable="false">
        <circle cx="24" cy="24" r="22" fill="currentColor"/>
        <circle cx="16" cy="19" r="2" fill="#173a50"/><circle cx="32" cy="19" r="2" fill="#173a50"/>
        @if($faceValue === 'very_good')<path d="M15 28q9 12 18 0" fill="none" stroke="#173a50" stroke-width="2.5" stroke-linecap="round"/>
        @elseif($faceValue === 'bad')<path d="M15 34q9-12 18 0" fill="none" stroke="#173a50" stroke-width="2.5" stroke-linecap="round"/>
        @else<path d="M16 30h16" fill="none" stroke="#173a50" stroke-width="2.5" stroke-linecap="round"/>@endif
    </svg>
</span>
