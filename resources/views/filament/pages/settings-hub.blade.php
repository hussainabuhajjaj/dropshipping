<x-filament-panels::page>
    <div x-data="{ q: '' }" class="sh">
        <div class="sh-search">
            <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                <x-filament::input
                    type="search"
                    x-model.debounce.150ms="q"
                    placeholder="Search settings, e.g. WhatsApp, tax, Arabic, Stripe…"
                    aria-label="Search settings"
                />
            </x-filament::input.wrapper>
        </div>

        @php($groups = $this->getSettingsGroups())
        @php($haystacks = collect($groups)->map(fn ($group) => collect($group['items'])->map(fn ($item) => \Illuminate\Support\Str::lower($item['label'].' '.$item['description'].' '.$item['keywords'].' '.$group['label']))->all()))
        @foreach ($groups as $groupKey => $group)
            <section
                x-show="!q || @js($haystacks[$groupKey]).some(h => h.includes(q.toLowerCase().trim()))"
                class="sh-group"
            >
                <h2 class="sh-group__title">
                    <x-filament::icon :icon="$group['icon']" class="sh-icon" />
                    {{ $group['label'] }}
                </h2>

                <div class="sh-grid">
                    @foreach ($group['items'] as $index => $item)
                        @php($haystack = $haystacks[$groupKey][$index])
                        <a
                            href="{{ $item['url'] }}"
                            x-bind:hidden="!!q && !@js($haystack).includes(q.toLowerCase().trim())"
                            class="sh-card"
                        >
                            <span class="sh-card__icon">
                                <x-filament::icon :icon="$item['icon']" class="sh-icon" />
                            </span>
                            <span class="sh-card__text">
                                <span class="sh-card__title">{{ $item['label'] }}</span>
                                <span class="sh-card__desc">{{ $item['description'] }}</span>
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach

        <p
            x-cloak
            x-show="q && !@js($haystacks->flatten()->values()).some(h => h.includes(q.toLowerCase().trim()))"
            class="sh-empty"
        >
            No settings match “<span x-text="q"></span>”.
        </p>
    </div>

    <style>
        .sh { display: flex; flex-direction: column; gap: 1.75rem; }
        .sh-search { max-width: 36rem; }
        .sh-group { display: flex; flex-direction: column; gap: .75rem; }
        .sh-group__title { display: flex; align-items: center; gap: .5rem; font-size: .75rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--gray-500); }
        .sh-icon { width: 1.25rem; height: 1.25rem; }
        .sh-grid { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(17rem, 1fr)); }
        .sh-card { display: flex; align-items: flex-start; gap: .75rem; padding: 1rem; border-radius: .75rem; border: 1px solid var(--gray-200); background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / .04); transition: border-color .15s, box-shadow .15s; }
        .sh-card:hover { border-color: var(--primary-500); box-shadow: 0 4px 12px rgb(0 0 0 / .06); }
        .sh-card:focus-visible { outline: 2px solid var(--primary-500); outline-offset: 2px; }
        .sh-card[hidden] { display: none; }
        .sh-card__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; border-radius: .5rem; background: var(--primary-50); color: var(--primary-600); }
        .sh-card__text { min-width: 0; }
        .sh-card__title { display: block; font-size: .875rem; font-weight: 600; color: var(--gray-950); }
        .sh-card:hover .sh-card__title { color: var(--primary-600); }
        .sh-card__desc { display: block; margin-top: .125rem; font-size: .75rem; line-height: 1.4; color: var(--gray-500); }
        .sh-empty { font-size: .875rem; color: var(--gray-500); }
        .dark .sh-card { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
        .dark .sh-card__title { color: #fff; }
        .dark .sh-card__icon { background: rgb(255 255 255 / .05); color: var(--primary-400); }
    </style>
</x-filament-panels::page>
