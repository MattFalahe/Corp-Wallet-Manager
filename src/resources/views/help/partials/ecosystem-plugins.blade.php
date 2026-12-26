{{-- Every plugin Corp Wallet Manager works with and whether this server has
     it: the crucial ones, a divider, then the optional ones. --}}
@php
    $about = [
        'manager-core' => [
            'icon' => 'fa-network-wired',
            'url' => 'https://github.com/MattFalahe/manager-core',
            'text' => 'The hub of the plugin ecosystem. It carries events and data between the plugins, so each one can use what the others know.',
            'here' => 'Corp Wallet Manager publishes its wallet alerts and member milestones through it, other plugins read its contribution, ratting, tax compliance and wallet figures through it, and Ratting Manager\'s figures reach Corp Wallet Manager through it.' . (auth()->user()->can('global.superuser') ? ' From Manager Core 1.2.1 its Diagnostics also shows which version of Corp Wallet Manager is installed.' : '') . ' Without it Corp Wallet Manager\'s own pages and Discord alerts work the same, and nothing is shared.',
        ],
        'mining-manager' => [
            'icon' => 'fa-gem',
            'url' => 'https://github.com/MattFalahe/Mining-Manager',
            'text' => 'Mining and moon tracking, with the mining tax bills and payments of every member.',
            'here' => 'Top Contributors tells mining tax payments from voluntary donations by Mining Manager\'s tax codes and the payments it took as tax, and shows paid against owed. The member page shows a tax compliance card, and tax compliance reaches HR Manager and the other plugins through Manager Core. Corp Wallet Manager reads it directly, so this works without Manager Core.',
        ],
        'ratting-manager' => [
            'icon' => 'fa-crosshairs',
            'url' => 'https://github.com/MattFalahe/Ratting-Manager',
            'text' => 'Who rats, where, when and how much they earn, from the corporation and character wallet journals.',
            'here' => 'From Ratting Manager 1.0.1, the member page shows My Ratting, Profit Attribution checks the corporation\'s cut against what landed in the corporation journal, and contribution drop alerts say when the member is on its Gone quiet list, for the corporations it tracks. It counts the ESS pilots received and the ratting of characters SeAT holds no wallet token for, which the corporation journal alone leaves out. It is read through Manager Core.',
        ],
        'buyback-manager' => [
            'icon' => 'fa-hand-holding-usd',
            'url' => 'https://github.com/MattFalahe/Buyback-Manager',
            'text' => 'Runs a corporation or player buyback: sellers appraise their items, put the quote\'s key in an in-game contract, and every contract is matched to its quote and checked.',
            'here' => 'The director page gets a Buyback tab: what the buyback paid out each month and from which wallet, who sold, the market value bought against what was paid, and the contracts still open. The member page shows My Buyback, the personal wallet shows buyback contracts as Buyback Sale and Buyback Purchase, and a large-transaction alert on a buyback payout names the contract and the seller. Corp Wallet Manager reads it directly, so this works without Manager Core.',
        ],
        'hr-manager' => [
            'icon' => 'fa-users',
            'url' => 'https://github.com/MattFalahe/HR-Manager',
            'text' => 'Follows your members and applicants: who is active, who has gone quiet, and what each one gives back to the corporation.',
            'here' => 'Its member profiles show each member\'s contribution, ratting, tax compliance and latest wallet entries from Corp Wallet Manager, and its Corp Health page shows the corporation\'s financial pulse and where its ISK went. It reads them through Manager Core.',
        ],
        'seat-broadcast' => [
            'icon' => 'fa-bullhorn',
            'url' => 'https://github.com/MattFalahe/SeAT-Discord-Pings',
            'text' => 'Sends pings and broadcasts from SeAT to Discord, and keeps a list of your Discord roles with their colours.',
            'here' => 'Settings lists those roles to pick from for each webhook\'s role mention. SeAT Connector does the same, so one of the two is enough.',
        ],
        'seat-connector' => [
            'icon' => 'fa-plug',
            'url' => 'https://github.com/zenobio93/seat-connector',
            'text' => 'Links SeAT to your Discord server and knows its roles.',
            'here' => 'Settings lists those roles to pick from for each webhook\'s role mention. SeAT Broadcast does the same, so one of the two is enough, and the older Warlof Discord connector works too.',
        ],
    ];
    $groups = [
        'crucial' => ['Crucial', 'Needed for full functionality.'],
        'optional' => ['Optional', 'Each adds to one feature. Corp Wallet Manager works without them.'],
    ];
    $inGroup = array_count_values(array_column($ecosystem['plugins'], 'role'));
@endphp
<div class="help-card">
    <h3><i class="fas fa-puzzle-piece"></i> Plugins &amp; Ecosystem <span class="v3-badge">{{ trans('corpwalletmanager::help.v3_badge') }}</span></h3>
    <p>Corp Wallet Manager works on its own. These plugins add to it, and each one says whether this server has it, checked when this page opens.</p>

    @foreach($groups as $role => [$title, $line])
        @if(!$loop->first)
            <hr class="eco-divider">
        @endif
        <h4 class="eco-group">{{ $title }}</h4>
        <p class="eco-group-line">{{ ($inGroup[$role] ?? 0) > 0 ? $line : 'None.' }}</p>
        @foreach($ecosystem['plugins'] as $key => $plugin)
            @continue($plugin['role'] !== $role)
            <div class="eco-plugin">
                <div class="eco-plugin-head">
                    <i class="fas {{ $about[$key]['icon'] }}"></i>
                    <strong>{{ $plugin['name'] }}</strong>
                    <span class="eco-badges">
                        @foreach($plugin['badges'] as $badge)
                            <span class="badge badge-{{ $badge['tone'] }}{{ $badge['pulse'] ? ' eco-pulse' : '' }}">{{ $badge['label'] }}</span>
                        @endforeach
                    </span>
                </div>
                <p>{{ $about[$key]['text'] }}</p>
                <p><strong>In Corp Wallet Manager:</strong> {{ $about[$key]['here'] }}</p>
                <a href="{{ $about[$key]['url'] }}" target="_blank" rel="noopener" class="eco-link"><i class="fab fa-github"></i> {{ $plugin['name'] }} on GitHub</a>
            </div>
        @endforeach
    @endforeach
</div>
