{{-- Features that need another plugin get boxes of their own, so a missing
     plugin shows on the feature it takes away. Red: a crucial plugin is
     missing, or the connection to it is not built yet. Yellow: only an
     optional one is missing. --}}
@php
    $hub = $ecosystem['hub'];
    $mm = $ecosystem['features']['mm-tax'];
    $rm = $ecosystem['features']['rm-ratting'];
    $hr = $ecosystem['features']['hr-figures'];
    $bb = $ecosystem['features']['bb-buyback'];
    $roleNames = $ecosystem['features']['role-names'];
@endphp
<h4 class="eco-heading"><i class="fas fa-project-diagram"></i> With other plugins</h4>
<p>These need another plugin. <a href="#plugins" data-goto="plugins">Plugins &amp; Ecosystem</a> says what each one adds and whether this server has it.</p>
<div class="feature-grid">
    <div class="feature-item eco-box eco-hub eco-{{ $hub['state'] }}{{ $hub['state'] !== 'on' ? ' eco-pulse' : '' }}">
        @if($hub['banner'])
            <span class="eco-banner">{{ $hub['banner'] }}</span>
        @endif
        <i class="fas fa-network-wired"></i>
        <h5>Manager Core: The Ecosystem Era</h5>
        <p>Manager Core links the plugins: what happens in one reaches the others, one can ask another for what it knows, and they share prices instead of each fetching its own.</p>
        <p>Through it, Corp Wallet Manager tells the other plugins about large transactions, low balances, unusual recipients, contribution drops, stalls and milestones, and members falling behind on mining tax. They can ask it for a member's contribution, ratting and tax compliance, or for the corporation's income and spending.</p>
        @if(!$hub['installed'])
            <p class="eco-note">Manager Core is not installed on this server. Corp Wallet Manager's own pages and Discord alerts work the same without it.</p>
        @endif
    </div>
    <div class="feature-item eco-box eco-{{ $mm['state'] }}{{ $mm['state'] !== 'on' ? ' eco-pulse' : '' }}">
        @if($mm['banner'])
            <span class="eco-banner">{{ $mm['banner'] }}</span>
        @endif
        <i class="fas fa-gem"></i>
        <h5>Mining tax from Mining Manager</h5>
        <p>Top Contributors tells mining tax payments from voluntary donations by Mining Manager's tax codes and the payments it took as tax, and its Tax Payment column shows paid against owed. The member page shows a tax compliance card, and its personal wallet shows tax payments as Mining Tax.</p>
        @if($mm['state'] === 'on')
            <span class="badge badge-success eco-tag">With Mining Manager</span>
        @else
            <p class="eco-note">Needs {{ $mm['needs'] }}. Until then tax payments and donations count together as Donations.</p>
        @endif
    </div>
    <div class="feature-item eco-box eco-{{ $rm['state'] }}{{ $rm['state'] !== 'on' ? ' eco-pulse' : '' }}">
        @if($rm['banner'])
            <span class="eco-banner">{{ $rm['banner'] }}</span>
        @endif
        <i class="fas fa-crosshairs"></i>
        <h5>Ratting from Ratting Manager <span class="v3-badge">{{ trans('corpwalletmanager::help.v3_badge') }}</span></h5>
        <p>For the corporations Ratting Manager tracks, the member page shows My Ratting: what the member got from ratting across their characters, bounties and ESS apart. Profit Attribution checks the corporation's cut against what landed in the corporation journal, and contribution drop alerts say when the member has gone quiet.</p>
        @if($rm['state'] === 'on')
            <span class="badge badge-success eco-tag">With Manager Core and Ratting Manager</span>
        @else
            <p class="eco-note">Needs {{ $rm['needs'] }}. Until then ratting is counted from the corporation journal alone.</p>
        @endif
    </div>
    <div class="feature-item eco-box eco-{{ $bb['state'] }}{{ $bb['state'] !== 'on' ? ' eco-pulse' : '' }}">
        @if($bb['banner'])
            <span class="eco-banner">{{ $bb['banner'] }}</span>
        @endif
        <i class="fas fa-hand-holding-usd"></i>
        <h5>Buyback from Buyback Manager <span class="v3-badge">{{ trans('corpwalletmanager::help.v3_badge') }}</span></h5>
        <p>The director page's Buyback tab shows what the corporation's buyback paid out each month, how much came from the corporation wallet and how much members paid from their own, who sold, the market value bought against what was paid, and the contracts still open. Members see what they sold in My Buyback, their personal wallet shows buyback contracts as Buyback Sale and Buyback Purchase, and a large-transaction alert on a buyback payout names the contract and the seller.</p>
        @if($bb['state'] === 'on')
            <span class="badge badge-success eco-tag">With Buyback Manager</span>
        @else
            <p class="eco-note">Needs {{ $bb['needs'] }}. Until then buyback payouts show as plain contract prices.</p>
        @endif
    </div>
    <div class="feature-item eco-box eco-{{ $hr['state'] }}{{ $hr['state'] !== 'on' ? ' eco-pulse' : '' }}">
        @if($hr['banner'])
            <span class="eco-banner">{{ $hr['banner'] }}</span>
        @endif
        <i class="fas fa-users"></i>
        <h5>Wallet figures in HR Manager</h5>
        <p>HR Manager's member profiles show each member's contribution, ratting, tax compliance and latest wallet entries from here, and its Corp Health page shows the corporation's financial pulse and where its ISK went.</p>
        @if($hr['state'] === 'on')
            <span class="badge badge-success eco-tag">With Manager Core and HR Manager</span>
        @else
            <p class="eco-note">Needs {{ $hr['needs'] }}. Corp Wallet Manager works the same without it.</p>
        @endif
    </div>
    <div class="feature-item eco-box eco-{{ $roleNames['state'] }}{{ $roleNames['state'] !== 'on' ? ' eco-pulse' : '' }}">
        @if($roleNames['banner'])
            <span class="eco-banner">{{ $roleNames['banner'] }}</span>
        @endif
        <i class="fas fa-user-tag"></i>
        <h5>Roles picked by name</h5>
        <p>Settings lists your Discord roles to pick from for each webhook's role mention, and shows each mention by its role's name.</p>
        @if($roleNames['state'] === 'on')
            <span class="badge badge-success eco-tag">With {{ $roleNames['using'] }}</span>
        @else
            <p class="eco-note">Needs {{ $roleNames['needs'] }}. Until then, type a role as its ID.</p>
        @endif
    </div>
</div>
