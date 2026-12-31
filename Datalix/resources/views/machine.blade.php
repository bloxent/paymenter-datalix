@php
    $s = $this->server;
    $on = ($s['state'] ?? null) === 'running';
    $busy = in_array($s['state'] ?? null, ['starting', 'stopping', 'shutdown', 'installing', 'createbackup', 'restorebackup', 'migrating', 'rescue', 'preorder'], true);
@endphp
<div class="bx" @if ($s['state'] ?? null) wire:poll.10s.visible @endif>
    @include('datalix::kit')
    @if (! $s)
        <div class="bx-box bx-stack">
            <p>{{ __('datalix::t.silent') }}</p>
            <div class="bx-fit"><x-button.secondary wire:click="$refresh">{{ __('datalix::t.look_again') }}</x-button.secondary></div>
        </div>
    @else
        <section class="bx-box bx-stack">
            <div class="bx-row is-apart">
                <div>
                    <h2 class="bx-head">{{ __('datalix::t.kind_'.$s['kind']) }}</h2>
                    @if ($s['state'])
                        <p class="bx-state {{ $on ? 'is-good' : ($busy ? 'is-wait' : '') }}" role="status">{{ __('datalix::t.state_'.($on ? 'running' : ($busy ? 'busy' : ($s['state'] === 'stopped' ? 'stopped' : 'other')))) }}</p>
                    @endif
                </div>
                @if ($s['state'])
                    <div class="bx-row">
                        @if ($on)
                            <div><x-button.secondary wire:click="press('restart')" wire:loading.attr="disabled">{{ __('datalix::t.restart') }}</x-button.secondary></div>
                            <div><x-button.secondary wire:click="press('shutdown')" wire:loading.attr="disabled">{{ __('datalix::t.shutdown') }}</x-button.secondary></div>
                        @else
                            <div><x-button.primary wire:click="press('start')" wire:loading.attr="disabled" :disabled="$busy">{{ __('datalix::t.start') }}</x-button.primary></div>
                        @endif
                        @if ($busy)
                            <div><x-button.secondary wire:click="press('stop')" wire:confirm="{{ __('datalix::t.stop_ask') }}" wire:loading.attr="disabled">{{ __('datalix::t.stop') }}</x-button.secondary></div>
                        @endif
                    </div>
                @endif
            </div>
            <dl class="bx-facts">
                @foreach (array_filter(['cores' => $s['cores'], 'memory' => $s['memory'] ? round($s['memory'] / 1024, 1).' GB' : null, 'disk' => $s['disk'] ? round($s['disk'] / 1024).' GB' : null, 'domain' => $s['domain']]) as $name => $value)
                    <div><dt>{{ __("datalix::t.$name") }}</dt><dd><bdi>{{ $value }}</bdi></dd></div>
                @endforeach
            </dl>
        </section>

        @if ($s['user'] || $s['ipv4'] || $s['ipv6'])
            <section class="bx-box bx-stack">
                <h2 class="bx-head">{{ __('datalix::t.access') }}</h2>
                <dl class="bx-facts" style="--bx-min: 12rem">
                    @if ($s['user'])
                        <div><dt>{{ __('datalix::t.user') }}</dt><dd><bdi>{{ $s['user'] }}</bdi></dd></div>
                        <div>
                            <dt>{{ __('datalix::t.password') }}</dt>
                            @if ($password !== null)<dd><bdi class="select-all">{{ $password !== '' ? $password : __('datalix::t.no_password') }}</bdi></dd>@endif
                            <div class="bx-row">
                                <button type="button" class="bx-link" wire:click="reveal">{{ __($password === null ? 'datalix::t.show' : 'datalix::t.hide') }}</button>
                                @if ($s['kind'] === 'kvm')
                                    <button type="button" class="bx-link" wire:click="renew" wire:confirm="{{ __('datalix::t.password_ask') }}">{{ __('datalix::t.new_password') }}</button>
                                @endif
                            </div>
                        </div>
                    @endif
                    @foreach ($s['ipv6'] as $one)
                        <div><dt>{{ __('datalix::t.address6') }}</dt><dd><bdi class="select-all">{{ $one['firstip'] ?? $one['subnet'] ?? '' }}</bdi></dd></div>
                    @endforeach
                </dl>
                <ul class="bx-list">
                    @foreach ($s['ipv4'] as $one)
                        @php $key = str_replace('.', '_', $one['ip']); @endphp
                        <li wire:key="ip-{{ $key }}" x-data="{ open: false }">
                            <div class="bx-row is-apart">
                                <div><span class="bx-quiet">{{ __('datalix::t.address') }}</span><p><strong><bdi class="select-all">{{ $one['ip'] }}</bdi></strong></p></div>
                                @if ($s['kind'] === 'kvm')<button type="button" class="bx-link" x-on:click="open = ! open" x-bind:aria-expanded="open">{{ __('datalix::t.name') }}</button>@endif
                            </div>
                            @if ($s['kind'] === 'kvm')
                                <form class="bx-row" style="align-items: end; margin-top: .75rem" x-show="open" x-cloak wire:submit="name('{{ $one['ip'] }}')">
                                    <div style="flex: 1 1 16rem"><x-form.input name="names.{{ $key }}" :label="__('datalix::t.name_help')" :placeholder="$one['rdns'] ?? ''" wire:model="names.{{ $key }}" dir="ltr" /></div>
                                    <div><x-button.secondary type="submit">{{ __('datalix::t.save') }}</x-button.secondary></div>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($s['kind'] === 'kvm' && $this->systems)
            <section class="bx-box bx-stack">
                <div><h2 class="bx-head">{{ __('datalix::t.reinstall') }}</h2><p class="bx-quiet">{{ __('datalix::t.reinstall_help') }}</p></div>
                <form class="bx-stack" wire:submit="again">
                    <x-form.select name="os" :label="__('datalix::t.system')" wire:model="os">
                        <option value="">{{ __('datalix::t.pick') }}</option>
                        @foreach ($this->systems as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </x-form.select>
                    <x-form.checkbox name="sure" :label="__('datalix::t.sure')" wire:model="sure" />
                    <div class="bx-fit"><x-button.danger type="submit">{{ __('datalix::t.reinstall') }}</x-button.danger></div>
                </form>
            </section>
        @endif
    @endif
</div>
