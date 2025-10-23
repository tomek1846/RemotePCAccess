<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();
auth_start_session();

function admin_roles_sanitize_color(string $color): string
{
    $normalized = trim($color);
    if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $normalized) !== 1) {
        return '#38bdf8';
    }

    return strtolower($normalized);
}

function admin_roles_color_value(array $config, string $fallback = '#38bdf8'): string
{
    $type = $config['type'] ?? 'static';
    $colors = $config['colors'] ?? [];
    $sanitized = [];
    foreach ($colors as $color) {
        $sanitized[] = admin_roles_sanitize_color((string) $color);
    }

    if ($type === 'none') {
        return 'transparent';
    }

    if ($type === 'static') {
        return $sanitized[0] ?? $fallback;
    }

    if (!$sanitized) {
        $sanitized[] = $fallback;
    }

    if ($type === 'gradient-2' || $type === 'gradient-3') {
        return 'linear-gradient(135deg, ' . implode(', ', $sanitized) . ')';
    }

    return $fallback;
}

function admin_roles_glow_value(array $config): string
{
    $type = $config['type'] ?? 'none';
    if ($type === 'none') {
        return 'none';
    }

    $colors = $config['colors'] ?? [];
    $sanitized = [];
    foreach ($colors as $color) {
        $sanitized[] = admin_roles_sanitize_color((string) $color);
    }

    if (!$sanitized) {
        return 'none';
    }

    $shadows = [];
    foreach ($sanitized as $index => $color) {
        $distance = 6 + ($index * 6);
        $shadows[] = '0 0 ' . $distance . 'px ' . $color;
    }

    return implode(', ', $shadows);
}

function admin_roles_border_radius(string $type): string
{
    switch ($type) {
        case 'pill':
            return '999px';
        case 'square':
            return '0.8rem';
        default:
            return '0.9rem';
    }
}

function admin_roles_style_tokens(array $role): array
{
    $border = $role['border'] ?? [];
    $borderType = $border['type'] ?? 'none';
    $borderBackground = $border['background'] ?? ['type' => 'none'];

    return [
        'background' => admin_roles_color_value($role['color'] ?? []),
        'border_background' => $borderType === 'none'
            ? 'transparent'
            : admin_roles_color_value($borderBackground, '#38bdf8'),
        'border_size' => $borderType === 'none' ? '0' : '0.18rem',
        'radius' => admin_roles_border_radius($borderType),
        'glow' => admin_roles_glow_value($role['glow'] ?? []),
    ];
}

function admin_roles_css_variables(array $tokens): array
{
    return [
        '--role-background' => $tokens['background'] ?? '#38bdf8',
        '--role-border-background' => $tokens['border_background'] ?? 'transparent',
        '--role-border-size' => $tokens['border_size'] ?? '0',
        '--role-radius' => $tokens['radius'] ?? '0.9rem',
        '--role-glow' => $tokens['glow'] ?? 'none',
    ];
}

function admin_roles_style_attribute(array $tokens): string
{
    $variables = admin_roles_css_variables($tokens);
    $fragments = [];
    foreach ($variables as $name => $value) {
        $fragments[] = $name . ': ' . $value . ';';
    }

    if (!$fragments) {
        return '';
    }

    return ' style="' . htmlspecialchars(implode(' ', $fragments), ENT_QUOTES) . '"';
}

function admin_roles_html_attributes(array $attributes): string
{
    $parts = [];
    foreach ($attributes as $name => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $parts[] = $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
    }

    return $parts ? ' ' . implode(' ', $parts) : '';
}

function admin_roles_style_data_attributes(array $tokens): string
{
    $attributes = [
        'data-role-style-background' => $tokens['background'] ?? '',
        'data-role-style-border-background' => $tokens['border_background'] ?? '',
        'data-role-style-border-size' => $tokens['border_size'] ?? '',
        'data-role-style-radius' => $tokens['radius'] ?? '',
        'data-role-style-glow' => $tokens['glow'] ?? '',
    ];

    return admin_roles_html_attributes($attributes);
}

function admin_roles_json(array $value): string
{
    return json_encode(array_values($value), JSON_UNESCAPED_SLASHES);
}

$roles = [
    [
        'name' => 'super-admin',
        'display_name' => 'Administrator Główny',
        'description' => 'Pełna kontrola nad konfiguracją, bezpieczeństwem i infrastrukturą systemu.',
        'members' => 42,
        'color' => [
            'type' => 'gradient-3',
            'colors' => ['#f97316', '#ec4899', '#8b5cf6'],
        ],
        'border' => [
            'type' => 'pill',
            'background' => [
                'type' => 'gradient-2',
                'colors' => ['#fde047', '#f97316'],
            ],
        ],
        'glow' => [
            'type' => 'gradient-3',
            'colors' => ['#fef3c7', '#facc15', '#fb7185'],
        ],
        'permissions' => [
            'Zarządzanie strukturą ról i uprawnień',
            'Dostęp do dzienników audytowych i konfiguracji bezpieczeństwa',
            'Nadzór nad agentami i zasobami krytycznymi',
        ],
        'segments' => ['Zespół bezpieczeństwa', 'Administracja systemu'],
        'last_updated' => new DateTimeImmutable('2024-02-18'),
        'tags' => ['Krytyczna rola', 'Wymagana 2FA'],
        'is_privileged' => true,
        'remote_friendly' => true,
        'requires_review' => true,
    ],
    [
        'name' => 'operations-manager',
        'display_name' => 'Menedżer Operacyjny',
        'description' => 'Koordynuje zespoły wsparcia oraz procesy utrzymania usług dla klientów końcowych.',
        'members' => 64,
        'color' => [
            'type' => 'gradient-2',
            'colors' => ['#38bdf8', '#6366f1'],
        ],
        'border' => [
            'type' => 'pill',
            'background' => [
                'type' => 'gradient-3',
                'colors' => ['#22d3ee', '#38bdf8', '#6366f1'],
            ],
        ],
        'glow' => [
            'type' => 'gradient-2',
            'colors' => ['#bae6fd', '#c7d2fe'],
        ],
        'permissions' => [
            'Zarządzanie zespołami wsparcia',
            'Podgląd statystyk i raportów SLA',
            'Planowanie zadań serwisowych',
        ],
        'segments' => ['Wsparcie techniczne', 'Zespół operacyjny'],
        'last_updated' => new DateTimeImmutable('2024-03-05'),
        'tags' => ['Rolą często przypisywana', 'Monitorowanie SLA'],
        'is_privileged' => true,
        'remote_friendly' => true,
        'requires_review' => false,
    ],
    [
        'name' => 'support-specialist',
        'display_name' => 'Specjalista Wsparcia',
        'description' => 'Realizuje zgłoszenia użytkowników i monitoruje stan agentów na przydzielonych komputerach.',
        'members' => 118,
        'color' => [
            'type' => 'static',
            'colors' => ['#22c55e'],
        ],
        'border' => [
            'type' => 'square',
            'background' => [
                'type' => 'gradient-2',
                'colors' => ['#4ade80', '#16a34a'],
            ],
        ],
        'glow' => [
            'type' => 'gradient-2',
            'colors' => ['#bbf7d0', '#86efac'],
        ],
        'permissions' => [
            'Podgląd stanu agentów i komputerów',
            'Tworzenie zgłoszeń serwisowych',
            'Współpraca z zespołem operacyjnym',
        ],
        'segments' => ['Wsparcie pierwszej linii', 'Monitoring'],
        'last_updated' => new DateTimeImmutable('2024-03-28'),
        'tags' => ['Najczęstsza rola', 'Wsparcie'],
        'is_privileged' => false,
        'remote_friendly' => true,
        'requires_review' => false,
    ],
    [
        'name' => 'auditor',
        'display_name' => 'Audytor Dostępu',
        'description' => 'Monitoruje poprawność przypisywania ról i analizuje historię logowań użytkowników.',
        'members' => 27,
        'color' => [
            'type' => 'gradient-2',
            'colors' => ['#facc15', '#fb923c'],
        ],
        'border' => [
            'type' => 'none',
            'background' => ['type' => 'none'],
        ],
        'glow' => [
            'type' => 'gradient-3',
            'colors' => ['#fef9c3', '#fde68a', '#fbbf24'],
        ],
        'permissions' => [
            'Analiza logów systemowych',
            'Raportowanie nieprawidłowych dostępów',
            'Rekomendacje zmian ról',
        ],
        'segments' => ['Audyt', 'Zespół bezpieczeństwa'],
        'last_updated' => new DateTimeImmutable('2024-04-11'),
        'tags' => ['Tryb tylko do odczytu'],
        'is_privileged' => true,
        'remote_friendly' => false,
        'requires_review' => true,
    ],
];

$roleCount = count($roles);
$totalMembers = 0;
$privilegedCount = 0;
$remoteFriendlyCount = 0;
$requiresReviewCount = 0;
$segmentsCounter = [];

foreach ($roles as $role) {
    $totalMembers += (int) ($role['members'] ?? 0);
    if (!empty($role['is_privileged'])) {
        $privilegedCount += (int) ($role['members'] ?? 0);
    }
    if (!empty($role['remote_friendly'])) {
        $remoteFriendlyCount++;
    }
    if (!empty($role['requires_review'])) {
        $requiresReviewCount++;
    }
    foreach ($role['segments'] as $segment) {
        $segmentsCounter[$segment] = ($segmentsCounter[$segment] ?? 0) + (int) ($role['members'] ?? 0);
    }
}

$sortedRoles = $roles;
usort($sortedRoles, static fn(array $a, array $b): int => ($b['members'] ?? 0) <=> ($a['members'] ?? 0));

$mostPopularRole = $sortedRoles[0] ?? null;
$roleDistribution = [];
foreach ($sortedRoles as $role) {
    $percentage = $totalMembers > 0 ? round(((int) $role['members'] / $totalMembers) * 100, 1) : 0.0;
    $roleDistribution[] = [
        'role' => $role,
        'share' => $percentage,
        'tokens' => admin_roles_style_tokens($role),
    ];
}
$roleDistribution = array_slice($roleDistribution, 0, 5);

arsort($segmentsCounter);
$topSegments = array_slice(array_keys($segmentsCounter), 0, 3);

$averageMembersPerRole = $roleCount > 0 ? $totalMembers / $roleCount : 0.0;
$pendingAssignments = 12;

$roleHighlights = [
    [
        'title' => 'Najwięcej użytkowników ma rolę',
        'value' => $mostPopularRole['display_name'] ?? 'brak danych',
        'description' => $mostPopularRole
            ? number_format((int) $mostPopularRole['members'], 0, ',', ' ') . ' osób posiada te uprawnienia.'
            : 'Brak przypisanych ról.',
    ],
    [
        'title' => 'Użytkownicy z uprawnieniami podwyższonymi',
        'value' => number_format($privilegedCount, 0, ',', ' '),
        'description' => 'Suma członków ról oznaczonych jako krytyczne.',
    ],
    [
        'title' => 'Średnia osób na rolę',
        'value' => number_format($averageMembersPerRole, 1, ',', ' '),
        'description' => 'Uśredniona liczba użytkowników przypadających na jedną rolę.',
    ],
];

$roleSummaryList = [
    sprintf(
        '%s użytkowników posiada role o uprawnieniach krytycznych: %s.',
        number_format($privilegedCount, 0, ',', ' '),
        $privilegedCount > 0
            ? implode(', ', array_map(static fn(array $role): string => $role['display_name'], array_filter($roles, static fn(array $role): bool => !empty($role['is_privileged']))))
            : 'brak danych'
    ),
    sprintf(
        'Najczęściej obsługiwane zespoły: %s.',
        $topSegments ? implode(', ', $topSegments) : 'brak danych'
    ),
    sprintf(
        '%d ról oznaczono jako przyjazne pracy zdalnej.',
        $remoteFriendlyCount
    ),
    sprintf(
        '%d ról wymaga cyklicznej weryfikacji i akceptacji bezpieczeństwa.',
        $requiresReviewCount
    ),
    sprintf(
        'Aktualnie oczekuje %d próśb o nadanie nowych ról użytkownikom.',
        $pendingAssignments
    ),
];

$roleAssignmentSuggestions = [
    ['nickname' => 'martyna.w', 'team' => 'Zespół wsparcia', 'last_active' => '3 minuty temu'],
    ['nickname' => 'patryk.k', 'team' => 'Monitoring', 'last_active' => '18 minut temu'],
    ['nickname' => 'anna.l', 'team' => 'Audyt', 'last_active' => '1 godzina temu'],
];

admin_page_start(
    'Panel administratora – Zarządzanie rolami',
    $currentUser,
    'roles',
    [
        'subtitle' => 'Twórz role, definiuj wygląd odznak i kontroluj uprawnienia zespołów',
        'page_id' => 'admin-roles',
        'scripts' => ['admin-roles.js'],
    ]
);
?>
<section class="dashboard-hero">
    <div>
        <h1>Zarządzanie rolami</h1>
        <p>Projektuj role, nadawaj je zespołom i monitoruj ich wykorzystanie w całym systemie RemoteAccesor.</p>
    </div>
    <dl class="dashboard-hero__meta">
        <div>
            <dt>Ról w systemie</dt>
            <dd><?= $roleCount ?></dd>
        </div>
        <div>
            <dt>Użytkownicy w rolach</dt>
            <dd><?= number_format($totalMembers, 0, ',', ' ') ?></dd>
        </div>
        <div>
            <dt>Role krytyczne</dt>
            <dd><?= $requiresReviewCount ?></dd>
        </div>
    </dl>
</section>
<section class="role-actions">
    <div class="role-actions__info">
        <h2>Panel zarządzania</h2>
        <p>Dodawaj, edytuj i usuwaj role. Statystyki i wykresy pomagają szybko zidentyfikować najbardziej obciążone zespoły.</p>
    </div>
    <div class="role-actions__buttons">
        <button type="button" class="btn btn--primary" data-role-create-open>Dodaj nową rolę</button>
        <button type="button" class="btn btn--ghost" data-role-create-open data-role-open-template="auditor">Utwórz na bazie szablonu</button>
    </div>
</section>
<section class="role-overview">
    <div class="role-overview__grid">
        <?php foreach ($roleHighlights as $highlight): ?>
            <article class="role-overview__card dashboard-card">
                <h2><?= htmlspecialchars($highlight['title']) ?></h2>
                <dl>
                    <div>
                        <dt>Wartość</dt>
                        <dd><?= htmlspecialchars($highlight['value']) ?></dd>
                    </div>
                </dl>
                <p class="dashboard-card__hint"><?= htmlspecialchars($highlight['description']) ?></p>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<section class="role-chart">
    <header class="role-chart__header">
        <div>
            <h2>Najczęściej spotykane role</h2>
            <p>Wizualizacja pokazuje udział procentowy ról wśród wszystkich użytkowników. Pomoże to zdecydować, które role wymagają dodatkowej optymalizacji.</p>
        </div>
        <div class="role-chart__meta">
            <span>Łączna liczba użytkowników: <strong><?= number_format($totalMembers, 0, ',', ' ') ?></strong></span>
            <span>Oczekujące przypisania: <strong><?= $pendingAssignments ?></strong></span>
        </div>
    </header>
    <div class="role-chart__bars">
        <?php foreach ($roleDistribution as $item): ?>
            <?php $role = $item['role']; ?>
            <?php $tokens = $item['tokens']; ?>
            <article class="role-chart__bar"<?= admin_roles_style_attribute($tokens) ?>>
                <div class="role-chart__label">
                    <span><?= htmlspecialchars($role['display_name']) ?></span>
                    <span><?= number_format($item['share'], 1, ',', ' ') ?>%</span>
                </div>
                <div class="role-chart__meter" style="--role-share: <?= number_format($item['share'], 1, '.', '') ?>%;">
                    <span class="sr-only">Rola <?= htmlspecialchars($role['display_name']) ?> – <?= number_format($item['share'], 1, ',', ' ') ?>% udziału</span>
                </div>
                <p class="role-chart__hint">Najczęstsze zespoły: <?= htmlspecialchars(implode(', ', $role['segments'])) ?></p>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<section class="role-summary">
    <h2>Statystyki uprawnień</h2>
    <ul class="role-summary__list">
        <?php foreach ($roleSummaryList as $entry): ?>
            <li><?= htmlspecialchars($entry) ?></li>
        <?php endforeach; ?>
    </ul>
</section>
<section class="role-list">
    <h2>Lista ról</h2>
    <div class="role-list__grid">
        <?php foreach ($roles as $role): ?>
            <?php $tokens = admin_roles_style_tokens($role); ?>
            <article class="role-card" data-role-card>
                <header class="role-card__header">
                    <div>
                        <h3 class="role-card__title"><?= htmlspecialchars($role['display_name']) ?></h3>
                        <p class="role-card__subtitle">Ident. systemowy: <code><?= htmlspecialchars($role['name']) ?></code></p>
                    </div>
                    <div class="role-card__badge">
                        <span class="role-badge-wrapper"<?= admin_roles_style_attribute($tokens) ?>>
                            <span class="role-badge"><?= htmlspecialchars($role['display_name']) ?></span>
                        </span>
                    </div>
                </header>
                <p class="role-card__description"><?= htmlspecialchars($role['description']) ?></p>
                <dl class="role-card__stats">
                    <div>
                        <dt>Użytkownicy</dt>
                        <dd><?= number_format((int) $role['members'], 0, ',', ' ') ?></dd>
                    </div>
                    <div>
                        <dt>Zespoły</dt>
                        <dd><?= htmlspecialchars(implode(', ', $role['segments'])) ?></dd>
                    </div>
                    <div>
                        <dt>Ostatnia aktualizacja</dt>
                        <dd><?= htmlspecialchars($role['last_updated']->format('d.m.Y')) ?></dd>
                    </div>
                </dl>
                <div class="role-card__permissions">
                    <h4>Kluczowe uprawnienia</h4>
                    <ul>
                        <?php foreach ($role['permissions'] as $permission): ?>
                            <li><?= htmlspecialchars($permission) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="role-card__note">Szczegółowe przypisywanie uprawnień będzie dostępne w przyszłości.</p>
                </div>
                <footer class="role-card__footer">
                    <div class="role-card__tags">
                        <?php foreach ($role['tags'] as $tag): ?>
                            <span class="role-tag"><?= htmlspecialchars($tag) ?></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="role-card__actions">
                        <button type="button" class="btn btn--ghost" data-role-edit<?= admin_roles_style_data_attributes($tokens) ?> data-role-edit-name="<?= htmlspecialchars($role['name']) ?>" data-role-edit-display="<?= htmlspecialchars($role['display_name']) ?>" data-role-edit-color-type="<?= htmlspecialchars($role['color']['type']) ?>" data-role-edit-colors="<?= htmlspecialchars(admin_roles_json($role['color']['colors'])) ?>" data-role-edit-border-type="<?= htmlspecialchars($role['border']['type']) ?>" data-role-edit-border-colors="<?= htmlspecialchars(admin_roles_json($role['border']['background']['colors'] ?? [])) ?>" data-role-edit-border-color-type="<?= htmlspecialchars($role['border']['background']['type'] ?? 'none') ?>" data-role-edit-glow-type="<?= htmlspecialchars($role['glow']['type'] ?? 'none') ?>" data-role-edit-glow-colors="<?= htmlspecialchars(admin_roles_json($role['glow']['colors'] ?? [])) ?>">Edytuj rolę</button>
                        <button type="button" class="btn btn--danger" data-role-delete data-role-delete-name="<?= htmlspecialchars($role['display_name']) ?>">Usuń rolę</button>
                        <button type="button" class="btn btn--primary" data-role-assign-open<?= admin_roles_style_data_attributes($tokens) ?> data-role-assign-name="<?= htmlspecialchars($role['display_name']) ?>" data-role-assign-members="<?= (int) $role['members'] ?>">Nadaj rolę użytkownikom</button>
                    </div>
                </footer>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<div class="modal" data-role-modal data-role-create-modal hidden>
    <div class="modal__overlay" data-role-modal-dismiss></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="role-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-role-modal-dismiss></button>
        <header class="modal__header">
            <h2 id="role-modal-title" data-role-modal-title>Dodaj nową rolę</h2>
            <p>Uzupełnij szczegóły roli, aby nadać ją użytkownikom. Konfiguracja szczegółowych uprawnień zostanie dodana w przyszłości.</p>
        </header>
        <section class="modal__body">
            <form id="role-editor-form" class="role-form" data-role-form>
                <input type="hidden" name="role_mode" value="create" data-role-mode>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label for="role-name">Nazwa</label>
                        <input type="text" id="role-name" name="role_name" placeholder="np. support-specialist" autocomplete="off" required>
                    </div>
                    <div class="role-form__group">
                        <label for="role-display-name">Wyświetlana nazwa</label>
                        <input type="text" id="role-display-name" name="role_display_name" placeholder="np. Specjalista Wsparcia" required>
                    </div>
                </div>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label for="role-color-type">Rodzaj koloru roli</label>
                        <select id="role-color-type" name="role_color_type" data-role-color-type>
                            <option value="static">Kolor statyczny</option>
                            <option value="gradient-2">Gradient 2 kolorowy</option>
                            <option value="gradient-3">Gradient 3 kolorowy</option>
                        </select>
                    </div>
                    <div class="role-form__group">
                        <label for="role-border-type">Rodzaj obramowania</label>
                        <select id="role-border-type" name="role_border_type" data-role-border-type>
                            <option value="none">Brak obramowania</option>
                            <option value="pill">Obramowanie w kształcie pigułki</option>
                            <option value="square">Obramowanie kwadratowe</option>
                        </select>
                    </div>
                </div>
                <div class="role-form__group">
                    <label>Kolory roli</label>
                    <div class="role-form__color-groups">
                        <div class="role-form__color-group" data-role-color-for="role" data-role-color-group="static">
                            <input type="color" name="role_color_primary" value="#38bdf8" data-role-default-color="#38bdf8">
                        </div>
                        <div class="role-form__color-group" data-role-color-for="role" data-role-color-group="gradient-2" hidden>
                            <input type="color" name="role_color_gradient_1" value="#38bdf8" data-role-default-color="#38bdf8" disabled>
                            <input type="color" name="role_color_gradient_2" value="#6366f1" data-role-default-color="#6366f1" disabled>
                        </div>
                        <div class="role-form__color-group" data-role-color-for="role" data-role-color-group="gradient-3" hidden>
                            <input type="color" name="role_color_gradient_3a" value="#38bdf8" data-role-default-color="#38bdf8" disabled>
                            <input type="color" name="role_color_gradient_3b" value="#6366f1" data-role-default-color="#6366f1" disabled>
                            <input type="color" name="role_color_gradient_3c" value="#8b5cf6" data-role-default-color="#8b5cf6" disabled>
                        </div>
                    </div>
                </div>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label for="role-border-color-type">Kolor tła obramowania</label>
                        <select id="role-border-color-type" name="role_border_color_type" data-role-border-color-type>
                            <option value="none">Brak obramowania</option>
                            <option value="gradient-2">Gradient 2 kolorowy</option>
                            <option value="gradient-3">Gradient 3 kolorowy</option>
                        </select>
                    </div>
                    <div class="role-form__group">
                        <label for="role-glow-type">Poświata od tekstu</label>
                        <select id="role-glow-type" name="role_glow_type" data-role-glow-type>
                            <option value="none">Brak poświaty</option>
                            <option value="gradient-2">Gradient 2 kolorowy</option>
                            <option value="gradient-3">Gradient 3 kolorowy</option>
                        </select>
                    </div>
                </div>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label>Kolory tła obramowania</label>
                        <div class="role-form__color-groups">
                            <div class="role-form__color-group" data-role-color-for="border" data-role-color-group="gradient-2" hidden>
                                <input type="color" name="role_border_gradient_1" value="#22d3ee" data-role-default-color="#22d3ee" disabled>
                                <input type="color" name="role_border_gradient_2" value="#6366f1" data-role-default-color="#6366f1" disabled>
                            </div>
                            <div class="role-form__color-group" data-role-color-for="border" data-role-color-group="gradient-3" hidden>
                                <input type="color" name="role_border_gradient_3a" value="#fde047" data-role-default-color="#fde047" disabled>
                                <input type="color" name="role_border_gradient_3b" value="#f97316" data-role-default-color="#f97316" disabled>
                                <input type="color" name="role_border_gradient_3c" value="#f43f5e" data-role-default-color="#f43f5e" disabled>
                            </div>
                        </div>
                    </div>
                    <div class="role-form__group">
                        <label>Kolory poświaty</label>
                        <div class="role-form__color-groups">
                            <div class="role-form__color-group" data-role-color-for="glow" data-role-color-group="gradient-2" hidden>
                                <input type="color" name="role_glow_gradient_1" value="#bae6fd" data-role-default-color="#bae6fd" disabled>
                                <input type="color" name="role_glow_gradient_2" value="#c7d2fe" data-role-default-color="#c7d2fe" disabled>
                            </div>
                            <div class="role-form__color-group" data-role-color-for="glow" data-role-color-group="gradient-3" hidden>
                                <input type="color" name="role_glow_gradient_3a" value="#fde68a" data-role-default-color="#fde68a" disabled>
                                <input type="color" name="role_glow_gradient_3b" value="#f97316" data-role-default-color="#f97316" disabled>
                                <input type="color" name="role_glow_gradient_3c" value="#fb7185" data-role-default-color="#fb7185" disabled>
                            </div>
                        </div>
                    </div>
                </div>
                <p class="role-form__note">Ustalanie szczegółowych uprawnień i mapowanie ich na moduły systemu zostanie dodane w jednej z kolejnych aktualizacji.</p>
                <div class="role-preview" data-role-preview>
                    <h3>Podgląd roli</h3>
                    <div class="role-preview__sample">
                        <span class="role-badge-wrapper" data-role-preview-wrapper style="--role-background: #38bdf8; --role-border-background: transparent; --role-border-size: 0; --role-radius: 0.9rem; --role-glow: none;">
                            <span class="role-badge" data-role-preview-badge>Nowa rola</span>
                        </span>
                    </div>
                    <p class="role-preview__hint">Zmiany koloru, obramowania i poświaty aktualizują się na żywo, aby łatwiej dopasować wygląd do identyfikacji wizualnej zespołu.</p>
                </div>
            </form>
        </section>
        <footer class="modal__actions">
            <button type="button" class="btn btn--ghost" data-role-modal-dismiss>Anuluj</button>
            <button type="submit" class="btn btn--primary" form="role-editor-form" data-role-submit>Dodaj rolę</button>
        </footer>
    </div>
</div>
<div class="modal" data-role-modal data-role-assign-modal hidden>
    <div class="modal__overlay" data-role-modal-dismiss></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="assign-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-role-modal-dismiss></button>
        <header class="modal__header">
            <h2 id="assign-modal-title">Nadawanie ról użytkownikom</h2>
            <p>Wybierz użytkowników, którym chcesz przypisać wybraną rolę. Operacja zostanie zapisana po zatwierdzeniu.</p>
        </header>
        <section class="modal__body">
            <div class="role-assign" data-role-assign>
                <div class="role-assign__summary">
                    <p>Aktualnie edytowana rola:</p>
                    <p class="role-assign__title">Rola docelowa: <strong data-role-assign-role>Wybierz rolę</strong></p>
                    <span class="role-badge-wrapper" data-role-assign-badge-wrapper style="--role-background: #6366f1; --role-border-background: transparent; --role-border-size: 0; --role-radius: 0.9rem; --role-glow: none;">
                        <span class="role-badge" data-role-assign-badge>Wybierz rolę</span>
                    </span>
                    <p class="role-assign__meta">Liczba przypisanych użytkowników: <strong data-role-assign-count>0</strong></p>
                </div>
                <form class="role-assign__form" data-role-assign-form>
                    <label for="role-search">Szukaj użytkowników</label>
                    <input type="search" id="role-search" name="role_search" placeholder="np. anna.l" autocomplete="off">
                    <button type="submit" class="btn btn--primary">Nadaj rolę</button>
                </form>
                <div class="role-assign__suggestions">
                    <h3>Proponowani użytkownicy</h3>
                    <ul>
                        <?php foreach ($roleAssignmentSuggestions as $suggestion): ?>
                            <li>
                                <strong><?= htmlspecialchars($suggestion['nickname']) ?></strong>
                                <span><?= htmlspecialchars($suggestion['team']) ?></span>
                                <span>Aktywny: <?= htmlspecialchars($suggestion['last_active']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </section>
        <footer class="modal__actions">
            <button type="button" class="btn btn--ghost" data-role-modal-dismiss>Zamknij</button>
        </footer>
    </div>
</div>
<?php admin_page_end(['scripts' => ['admin-roles.js']]); ?>
