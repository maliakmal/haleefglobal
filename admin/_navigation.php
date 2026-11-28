<?php
declare(strict_types=1);

if (!isset($adminUser)) {
    http_response_code(404);
    exit;
}

$navIcons = [
    'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
    'learning' => '<path d="m2 9 10-5 10 5-10 5L2 9Zm4 2v6c3 3 9 3 12 0v-6m4-2v6"/>',
    'book' => '<path d="M4 19a2 2 0 0 1 2-2h14M6 3h14v18H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm3 5h6m-6 4h4"/>',
    'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-13 5h2m4 0h2"/>',
    'trainer' => '<circle cx="12" cy="8" r="3"/><path d="M5 20v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2"/>',
    'faq' => '<circle cx="12" cy="12" r="9"/><path d="M9.2 9a2.8 2.8 0 1 1 4.4 2.3c-1 .7-1.6 1.2-1.6 2.7m0 3h.01"/>',
    'commerce' => '<path d="M3 8h18l-1 13H4L3 8Zm5 0V6a4 4 0 0 1 8 0v2"/>',
    'orders' => '<path d="M7 3h10l3 3v15l-4-2-4 2-4-2-4 2V6l3-3Zm1 6h8m-8 4h8m-8 4h3"/>',
    'promo' => '<path d="M3 4h8l10 10-7 7L3 10V4Zm4 4h.01"/>',
    'payment' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18m-14 5h4"/>',
    'attendance' => '<path d="M9 5H5v16h14V5h-4m-6 8 2 2 4-4"/><rect x="9" y="3" width="6" height="4" rx="1"/>',
    'message' => '<path d="M4 4h16v12h-8l-5 4v-4H4V4Zm4 5h8m-8 3h5"/>',
    'interest' => '<path d="M6 3h9l4 4v14H6V3Zm9 0v5h4m-10 4h7m-7 4h7"/>',
    'templates' => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9h16m-9 0v11"/>',
    'queue' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
    'resources' => '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"/>',
    'chevron' => '<path d="m9 6 6 6-6 6"/>',
    'logout' => '<path d="M10 17v4H4V3h6v4m3 1 4 4-4 4m-5-4h12"/>',
];
$navIcon = static function (string $key) use ($navIcons): string {
    return '<svg class="admin-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . $navIcons[$key] . '</svg>';
};

$navPath = explode('?', $_SERVER['REQUEST_URI'] ?? '/admin', 2)[0];
$navPath = rtrim($navPath, '/');
// Private previews and payment evidence belong to their parent section.
if (preg_match('#^/admin/preview/(trainings|editions|trainers)/#', $navPath, $preview)) {
    $navPath = '/admin/' . $preview[1] . '/preview';
}
if (str_starts_with($navPath, '/admin/payment-evidence/')) $navPath = '/admin/orders/evidence';

$navMatch = static fn(string $href): bool => $navPath === $href
    || ($href !== '/admin' && str_starts_with($navPath, $href . '/'));
$navLink = static function (array $item, string $class = '') use ($navPath, $navMatch, $navIcon): void {
    [$href, $label, $icon] = $item;
    if ($href === null): ?>
        <span class="admin-nav-item admin-nav-unavailable"><?= $navIcon($icon) ?><span><?= e($label) ?></span><small>Coming next</small></span>
    <?php else: ?>
        <a class="admin-nav-item<?= $class === '' ? '' : ' ' . e($class) ?>" href="<?= e($href) ?>"<?= $navMatch($href) ? ' aria-current="' . ($navPath === $href ? 'page' : 'location') . '"' : '' ?>><?= $navIcon($icon) ?><span><?= e($label) ?></span></a>
    <?php endif;
};
$navGroups = [
    ['Learning catalogue', 'learning', [
        ['/admin/trainings', 'Trainings', 'book'],
        ['/admin/editions', 'Editions', 'calendar'],
        ['/admin/trainers', 'Trainers', 'trainer'],
        ['/admin/faqs', 'FAQ Library', 'faq'],
    ]],
    ['Bookings & payments', 'commerce', [
        ['/admin/orders', 'Orders & registrations', 'orders'],
        ['/admin/promo-codes', 'Promo codes', 'promo'],
        ['/admin/payment-methods', 'Payment methods', 'payment'],
        [null, 'Attendance', 'attendance'],
    ]],
    ['Communications', 'message', [
        ['/admin/contact-enquiries', 'Contact enquiries', 'message'],
        ['/admin/agenda-interest', 'Agenda interest', 'interest'],
        ['/admin/email-templates', 'Email templates', 'templates'],
        ['/admin/agenda-email', 'Agenda email queue', 'queue'],
    ]],
];
?>
<nav class="admin-nav" aria-label="Learning Console">
    <p class="admin-nav-kicker">Workspace</p>
    <?php $navLink(['/admin', 'Dashboard', 'dashboard'], 'admin-nav-root'); ?>
    <?php foreach ($navGroups as $navIndex => [$navLabel, $navGroupIcon, $navItems]):
        $hasCurrent = false;
        foreach ($navItems as [$href]) {
            if ($href !== null && $navMatch($href)) $hasCurrent = true;
        }
        $isOpen = $hasCurrent || ($navPath === '/admin' && $navIndex === 0);
        ?>
        <details class="admin-nav-group<?= $hasCurrent ? ' has-current' : '' ?>"<?= $isOpen ? ' open' : '' ?>>
            <summary class="admin-nav-item admin-nav-root"><?= $navIcon($navGroupIcon) ?><span><?= e($navLabel) ?></span><?= $navIcon('chevron') ?></summary>
            <ul class="admin-nav-children">
                <?php foreach ($navItems as $navItem): ?><li><?php $navLink($navItem); ?></li><?php endforeach; ?>
            </ul>
        </details>
    <?php endforeach; ?>
    <?php $navLink(['/admin/resources', 'Resources', 'resources'], 'admin-nav-root'); ?>
</nav>
<?php return $navIcon; ?>
