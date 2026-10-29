<?php
/* Navigation-only partial: never queries or mutates application data. */
$dockAccount = (string) ($_SESSION['username'] ?? 'Your account');
$dockId = (int) ($_SESSION['user_id'] ?? 0);
$dockEscape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$dockIcons = [
    'Home' => 'M3 11 12 3l9 8M5 10v11h5v-7h4v7h5V10',
    'Explore' => 'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0ZM16 8l-3 5-5 3 3-5Z',
    'Create' => 'M12 4v16M4 12h16',
    'Activity' => 'M3 12h4l3-8 4 16 3-8h4',
    'Profile' => 'M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM4 21v-2a8 8 0 0 1 16 0v2'
];
?>
<nav id="lbDock" class="lb-dock" hidden aria-label="Bubblegum shortcuts" data-account="<?= $dockId ?>">
    <?php foreach (array_keys($dockIcons) as $dockLabel): $dockKey = strtolower($dockLabel); ?>
    <section class="lb-panel" id="lb-panel-<?= $dockKey ?>" aria-labelledby="lb-title-<?= $dockKey ?>" tabindex="-1" hidden>
        <h2 id="lb-title-<?= $dockKey ?>"><?= $dockLabel ?></h2>
        <?php if ($dockKey === 'home'): ?>
            <p>Welcome back, <?= $dockEscape($dockAccount) ?>.</p>
            <a href="home.php">Home</a> · <a href="chat.php">Open chat</a>
        <?php elseif ($dockKey === 'explore'): ?>
            <label for="lbSearch">Search features</label>
            <input id="lbSearch" type="search" placeholder="Search features" autocomplete="off">
            <h3>Favourites</h3><ul id="lbFavourites"></ul>
            <h3>Features</h3><ul id="lbFeatures"></ul>
            <p id="lbNoFeatures" hidden>No matching features.</p>
        <?php elseif ($dockKey === 'create'): ?>
            <p>Start something</p><a href="chat.php" data-lb-action="new-chat">Find someone to chat with</a>
            <p class="lb-empty">Choose a contact in Chat to start a conversation. No drafts are saved here.</p>
        <?php elseif ($dockKey === 'activity'): ?>
            <p>Recently visited</p><ul id="lbRecent"></ul>
            <p class="lb-empty">For unread messages and contact requests, <a href="chat.php">open Chat</a>.</p>
        <?php else: ?>
            <p><?= $dockEscape($dockAccount) ?></p><p>Bubblegum account</p>
            <a href="profile.php">Edit profile</a> · <a href="logout.php">Sign out</a>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <div class="lb-rail" aria-label="Shortcuts">
        <div class="lb-rail-surface" aria-hidden="true"></div><div class="lb-indicator" aria-hidden="true"></div>
        <?php foreach ($dockIcons as $dockLabel => $dockPath): $dockKey = strtolower($dockLabel); ?>
        <button class="lb-tab" type="button" data-panel="<?= $dockKey ?>" aria-controls="lb-panel-<?= $dockKey ?>" aria-expanded="false">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= $dockPath ?>"/></svg>
            <span><?= $dockLabel ?></span><?php if ($dockKey === 'activity'): ?><span class="lb-badge" id="lbActivityBadge" hidden></span><?php endif; ?>
        </button>
        <?php endforeach; ?>
    </div>
</nav>
<nav class="lb-fallback" aria-label="Bubblegum shortcut links">
    <a href="home.php">Home</a><a href="chat.php">Explore contacts</a><a href="chat.php">Create conversation</a><a href="chat.php">Activity</a><a href="profile.php">Profile</a><a href="logout.php">Sign out</a>
</nav>
<script src="assets/js/logicbloom-nav.js" defer></script>
