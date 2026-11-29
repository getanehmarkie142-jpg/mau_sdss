<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

function sendCatalogResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

$catalogAction = (string) ($_GET['catalog'] ?? '');
if ($catalogAction !== '') {
    try {
        $pdo = getPDO();

        if ($catalogAction === 'colleges') {
            $stream = trim((string) ($_GET['stream'] ?? ''));
            if (!in_array($stream, ['Natural Science', 'Social Science'], true)) {
                sendCatalogResponse(['success' => false, 'message' => 'Select a valid stream.'], 400);
            }

            $collegeStmt = $pdo->prepare(
                'SELECT college_id, college_name, college_code, description
                 FROM colleges
                 WHERE stream = :stream AND status = :status
                 ORDER BY college_name ASC'
            );
            $collegeStmt->execute([':stream' => $stream, ':status' => 'active']);
            sendCatalogResponse(['success' => true, 'colleges' => $collegeStmt->fetchAll(PDO::FETCH_ASSOC)]);
        }

        if ($catalogAction === 'departments') {
            $collegeId = filter_var(
                $_GET['college_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($collegeId === false) {
                sendCatalogResponse(['success' => false, 'message' => 'Select a valid college.'], 400);
            }

            $collegeStmt = $pdo->prepare(
                'SELECT college_id, college_name, college_code, description, stream
                 FROM colleges
                 WHERE college_id = :college_id AND status = :status'
            );
            $collegeStmt->execute([':college_id' => $collegeId, ':status' => 'active']);
            $college = $collegeStmt->fetch(PDO::FETCH_ASSOC);
            if (!$college) {
                sendCatalogResponse(['success' => false, 'message' => 'That college is not available.'], 404);
            }

            $departmentStmt = $pdo->prepare(
                'SELECT id,
                        COALESCE(department_name, name) AS department_name,
                        COALESCE(department_code, code) AS department_code,
                        capacity
                 FROM departments
                 WHERE college_id = :college_id AND status = :status
                 ORDER BY department_name ASC'
            );
            $departmentStmt->execute([':college_id' => $collegeId, ':status' => 'active']);
            sendCatalogResponse([
                'success' => true,
                'college' => $college,
                'departments' => $departmentStmt->fetchAll(PDO::FETCH_ASSOC),
            ]);
        }

        sendCatalogResponse(['success' => false, 'message' => 'Unknown catalog request.'], 400);
    } catch (Throwable $e) {
        error_log('Public departments API error: ' . $e->getMessage());
        sendCatalogResponse(['success' => false, 'message' => 'The department catalog is temporarily unavailable. Please try again later.'], 500);
    }
}

$errorMessage = '';

$departmentBannerTitle = 'MEKDELA AMBA UNIVERSITY';
$departmentBannerSubtitle = 'COLLEGES & DEPARTMENTS';
$departmentIntroText = 'Mekdela Amba University comprises **6 broad colleges and 28 academic departments**, organized to provide students with effective education and to integrate **indigenous knowledge with modern technology and science**. Each department is structured to enable students to acquire **in-depth knowledge and practical skills** in their chosen professional fields.';

try {
    $pdo = getPDO();
    $settingsStmt = $pdo->query('SELECT setting_key, setting_value FROM system_settings');
    $settings = [];
    while ($row = $settingsStmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
    if (!empty($settings['department_intro_text'])) {
        $departmentIntroText = (string) $settings['department_intro_text'];
    }
    if (!empty($settings['department_banner_title'])) {
        $departmentBannerTitle = (string) $settings['department_banner_title'];
    }
    if (!empty($settings['department_banner_subtitle'])) {
        $departmentBannerSubtitle = (string) $settings['department_banner_subtitle'];
    }
} catch (Throwable $e) {
    error_log('Department intro settings error: ' . $e->getMessage());
}

function renderRichText(string $text): string
{
    $safeText = preg_replace('/\r\n|\r/', "\n", $text ?? '');
    $safeText = strip_tags($safeText, '<strong><b><em><i><br>');
    $safeText = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $safeText);
    $safeText = nl2br($safeText, false);
    return $safeText;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Mekdela Amba University | Colleges &amp; Departments</title>
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css" />
    <link rel="stylesheet" href="style.css" />
    <style>
        .stream-explorer {
            max-width: 1220px;
            margin: 0 auto;
            padding: 26px 20px 44px;
        }

        .stream-explorer [hidden] {
            display: none !important;
        }

        .explorer-heading {
            margin: 30px auto 10px;
            color: #123456;
            text-align: center;
            font-size: 2rem;
        }

        .explorer-lead {
            max-width: 700px;
            margin: 0 auto 26px;
            color: #56677a;
            text-align: center;
            line-height: 1.7;
        }

        .explorer-nav {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 28px 0 18px;
        }

        .explorer-nav-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .explorer-back,
        .catalog-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            min-height: 44px;
            border: 1px solid #c9d8e8;
            border-radius: 8px;
            padding: 10px 16px;
            background: #fff;
            color: #123f68;
            font: inherit;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: transform .18s ease, background-color .18s ease, box-shadow .18s ease;
        }

        .explorer-back:hover,
        .catalog-action:hover {
            transform: translateY(-2px);
            background: #edf5fc;
            box-shadow: 0 8px 18px rgba(18, 52, 86, .1);
        }

        .explorer-step {
            color: #5b6c7f;
            font-size: .95rem;
            font-weight: 700;
            text-align: right;
        }

        .stream-grid,
        .college-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .stream-card,
        .catalog-card {
            min-width: 0;
            border: 1px solid #d9e3ed;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 12px 30px rgba(18, 52, 86, .08);
            animation: catalog-enter .28s ease both;
        }

        .stream-card {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            padding: clamp(22px, 4vw, 34px);
            border-top: 4px solid #1769a6;
        }

        .stream-card.social {
            border-top-color: #138176;
        }

        .stream-icon,
        .catalog-card-icon {
            display: grid;
            width: 54px;
            height: 54px;
            flex: 0 0 54px;
            place-items: center;
            border-radius: 8px;
            background: #eaf3fb;
            color: #145b91;
            font-size: 1.4rem;
        }

        .social .stream-icon {
            background: #e8f5f2;
            color: #11766c;
        }

        .stream-card h3,
        .catalog-card h3 {
            margin: 20px 0 8px;
            color: #123456;
            font-size: 1.22rem;
        }

        .stream-card p,
        .catalog-card p {
            margin: 0 0 22px;
            color: #5b6c7f;
            line-height: 1.65;
        }

        .stream-card .catalog-action {
            margin-top: auto;
            border-color: #145b91;
            background: #145b91;
            color: #fff;
        }

        .stream-card.social .catalog-action {
            border-color: #11766c;
            background: #11766c;
        }

        .stream-card .catalog-action:hover {
            background: #0f456f;
        }

        .catalog-card {
            display: flex;
            align-items: flex-start;
            gap: 18px;
            padding: 22px;
        }

        .catalog-card-content {
            min-width: 0;
            flex: 1;
        }

        .catalog-card h3 {
            margin: 2px 0 7px;
        }

        .catalog-card p {
            margin-bottom: 14px;
        }

        .catalog-card .catalog-action {
            min-height: 40px;
            padding: 8px 13px;
        }

        .catalog-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin: 0 0 15px;
        }

        .catalog-meta span {
            border-radius: 4px;
            padding: 5px 8px;
            background: #edf3f8;
            color: #35536f;
            font-size: .84rem;
            font-weight: 700;
        }

        .department-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .department-entry {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
            min-width: 0;
            border: 1px solid #d9e3ed;
            border-left: 3px solid #1769a6;
            border-radius: 8px;
            padding: 16px;
            background: #fff;
            animation: catalog-enter .24s ease both;
        }

        .department-entry strong {
            color: #173b5d;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .department-code {
            flex: 0 0 auto;
            border-radius: 4px;
            padding: 5px 8px;
            background: #edf3f8;
            color: #35536f;
            font-size: .82rem;
            font-weight: 700;
        }

        .catalog-message {
            margin: 16px 0;
            border: 1px solid #d9e3ed;
            border-radius: 8px;
            padding: 18px;
            background: #f7fafc;
            color: #43566a;
            line-height: 1.6;
        }

        .catalog-message.error {
            border-color: #f0caca;
            background: #fff6f6;
            color: #9b2f2f;
        }

        .catalog-loading {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            min-height: 120px;
            color: #35536f;
            font-weight: 700;
        }

        .catalog-loading i {
            color: #1769a6;
        }

        @keyframes catalog-enter {
            from {
                opacity: 0;
                transform: translateY(8px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 700px) {
            .stream-explorer {
                padding: 18px 14px 32px;
            }

            .explorer-heading {
                font-size: 1.5rem;
            }

            .stream-grid,
            .college-grid,
            .department-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .explorer-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .explorer-step {
                text-align: left;
            }

            .catalog-card {
                gap: 13px;
                padding: 18px;
            }

            .department-entry {
                padding: 14px;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            .stream-card,
            .catalog-card,
            .department-entry {
                animation: none;
            }

            .explorer-back,
            .catalog-action {
                transition: none;
            }
        }
    </style>
</head>

<body>
    <header class="site-header">
        <div class="nav-container">
            <a href="home.html" class="brand">
                <img src="<?= e(getDashboardHeaderLogoUrl()) ?>" alt="Mekdela Amba University Logo" />
                <div class="brand-text">
                    <strong>MAU Placement Portal</strong>
                    <span>Student Department Placement System</span>
                </div>
            </a>

            <nav class="nav-links">
                <a href="home.html">Home</a>
                <a href="user-guide.php">User Guide</a>
                <a href="announcment.html">Announcements</a>
                <a href="FAQ.html">FAQ</a>
                <a href="contact.html">Contact Us</a>
                <a href="login.html?show=1" class="login-btn">Login</a>
            </nav>
        </div>
    </header>

    <main class="main-content">
        <section class="section college-directory">
            <div class="college-banner"><?= e($departmentBannerTitle) ?></div>
            <div class="college-sub-banner"><?= e($departmentBannerSubtitle) ?></div>

            <div class="college-intro-wrap">
                <div class="college-intro-card">
                    <p class="college-intro-text"><?= renderRichText($departmentIntroText) ?></p>
                </div>
            </div>

            <section class="stream-explorer" id="stream-explorer" aria-label="Explore colleges and departments">
                <h2 class="explorer-heading">Explore Departments</h2>
                <p class="explorer-lead">Choose an academic stream to browse its colleges, then open a college to see
                    its active departments.</p>

                <nav class="explorer-nav" id="explorer-nav" aria-label="Catalog navigation" hidden>
                    <div class="explorer-nav-actions">
                        <button class="explorer-back" id="back-to-streams" type="button" hidden>
                            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All streams
                        </button>
                        <button class="explorer-back" id="back-to-colleges" type="button" hidden>
                            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to colleges
                        </button>
                    </div>
                    <span class="explorer-step" id="explorer-step"></span>
                </nav>

                <div class="catalog-loading" id="catalog-loading" role="status" aria-live="polite" hidden>
                    <i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                    <span>Loading catalog...</span>
                </div>
                <div class="catalog-message error" id="catalog-error" role="alert" hidden></div>
                <div class="catalog-message" id="catalog-empty" role="status" hidden></div>

                <section class="stream-grid" id="stream-view" aria-label="Select a stream">
                    <article class="stream-card natural">
                        <div class="stream-icon"><i class="fa-solid fa-flask" aria-hidden="true"></i></div>
                        <h3>Natural Science</h3>
                        <p>Explore science, technology, computing, and agriculture programs.</p>
                        <button class="catalog-action" type="button" data-stream="Natural Science">
                            Explore Natural Science <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </button>
                    </article>
                    <article class="stream-card social">
                        <div class="stream-icon"><i class="fa-solid fa-scale-balanced" aria-hidden="true"></i></div>
                        <h3>Social Science</h3>
                        <p>Browse law, business, economics, and social science programs.</p>
                        <button class="catalog-action" type="button" data-stream="Social Science">
                            Explore Social Science <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </button>
                    </article>
                </section>

                <section id="college-view" hidden aria-live="polite">
                    <h3 class="explorer-heading" id="college-view-title"></h3>
                    <div class="college-grid" id="college-grid"></div>
                </section>

                <section id="department-view" hidden aria-live="polite">
                    <h3 class="explorer-heading" id="department-view-title"></h3>
                    <p class="explorer-lead" id="department-view-description" hidden></p>
                    <div class="department-grid" id="department-grid"></div>
                </section>
            </section>
        </section>
    </main>

    <footer class="footer">
        <div class="footer-grid">
            <div class="footer-brand">
                <div class="footer-brand-logo">
                    <img src="<?= e(getDashboardLogoUrl()) ?>" alt="Mekdela Amba University Logo" />
                </div>
                <p class="footer-copyright"><?= e(getDashboardCopyrightText()) ?></p>
                <p class="footer-developer-credit">Developed by:- Getaneh Markie Yeshanew | Department of Computer
                    Science</p>
            </div>
        </div>
    </footer>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const explorer = document.getElementById('stream-explorer');
            const streamView = document.getElementById('stream-view');
            const collegeView = document.getElementById('college-view');
            const departmentView = document.getElementById('department-view');
            const nav = document.getElementById('explorer-nav');
            const backToStreams = document.getElementById('back-to-streams');
            const backToColleges = document.getElementById('back-to-colleges');
            const stepLabel = document.getElementById('explorer-step');
            const loading = document.getElementById('catalog-loading');
            const errorMessage = document.getElementById('catalog-error');
            const emptyMessage = document.getElementById('catalog-empty');
            const collegeGrid = document.getElementById('college-grid');
            const departmentGrid = document.getElementById('department-grid');
            let activeStream = '';
            let requestNumber = 0;

            const setView = (view) => {
                streamView.hidden = view !== 'streams';
                collegeView.hidden = view !== 'colleges';
                departmentView.hidden = view !== 'departments';
                nav.hidden = view === 'streams';
                backToStreams.hidden = view === 'streams';
                backToColleges.hidden = view !== 'departments';
                stepLabel.textContent = view === 'colleges'
                    ? `${activeStream} / Colleges`
                    : view === 'departments' ? `${activeStream} / Departments` : '';
            };

            const clearMessages = () => {
                loading.hidden = true;
                errorMessage.hidden = true;
                emptyMessage.hidden = true;
                errorMessage.textContent = '';
                emptyMessage.textContent = '';
            };

            const showLoading = (message) => {
                clearMessages();
                loading.querySelector('span').textContent = message;
                loading.hidden = false;
                explorer.setAttribute('aria-busy', 'true');
            };

            const finishLoading = () => {
                loading.hidden = true;
                explorer.setAttribute('aria-busy', 'false');
            };

            const showError = (message) => {
                errorMessage.textContent = message;
                errorMessage.hidden = false;
            };

            const makeElement = (tag, className, text) => {
                const element = document.createElement(tag);
                if (className) element.className = className;
                if (text !== undefined) element.textContent = text;
                return element;
            };

            const fetchCatalog = async (url, requestId) => {
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || 'The catalog could not be loaded.');
                }
                if (requestId !== requestNumber) return null;
                return payload;
            };

            const loadColleges = async (stream) => {
                activeStream = stream;
                setView('colleges');
                document.getElementById('college-view-title').textContent = `${stream} Colleges`;
                collegeGrid.replaceChildren();
                const requestId = ++requestNumber;
                showLoading('Loading colleges...');

                try {
                    const payload = await fetchCatalog(`departments.php?catalog=colleges&stream=${encodeURIComponent(stream)}`, requestId);
                    if (!payload) return;
                    finishLoading();
                    if (payload.colleges.length === 0) {
                        emptyMessage.textContent = `No active colleges are currently available in ${stream}.`;
                        emptyMessage.hidden = false;
                        return;
                    }

                    for (const college of payload.colleges) {
                        const card = makeElement('article', 'catalog-card');
                        const icon = makeElement('div', 'catalog-card-icon');
                        const iconGlyph = makeElement('i', 'fa-solid fa-building-columns');
                        iconGlyph.setAttribute('aria-hidden', 'true');
                        icon.append(iconGlyph);
                        const content = makeElement('div', 'catalog-card-content');
                        content.append(makeElement('h3', '', college.college_name));
                        if (college.description) content.append(makeElement('p', '', college.description));
                        const meta = makeElement('div', 'catalog-meta');
                        if (college.college_code) meta.append(makeElement('span', '', `Code: ${college.college_code}`));
                        meta.append(makeElement('span', '', stream));
                        content.append(meta);
                        const action = makeElement('button', 'catalog-action', 'View departments');
                        action.type = 'button';
                        action.dataset.collegeId = String(college.college_id);
                        const arrow = makeElement('i', 'fa-solid fa-arrow-right');
                        arrow.setAttribute('aria-hidden', 'true');
                        action.append(arrow);
                        content.append(action);
                        card.append(icon, content);
                        collegeGrid.append(card);
                    }
                } catch (error) {
                    if (requestId !== requestNumber) return;
                    finishLoading();
                    showError(error.message || 'The colleges could not be loaded. Please try again.');
                }
            };

            const loadDepartments = async (collegeId) => {
                const requestId = ++requestNumber;
                setView('departments');
                departmentGrid.replaceChildren();
                document.getElementById('department-view-description').hidden = true;
                showLoading('Loading departments...');

                try {
                    const payload = await fetchCatalog(`departments.php?catalog=departments&college_id=${encodeURIComponent(collegeId)}`, requestId);
                    if (!payload) return;
                    finishLoading();
                    const college = payload.college;
                    document.getElementById('department-view-title').textContent = college.college_name;
                    const description = document.getElementById('department-view-description');
                    if (college.description) {
                        description.textContent = college.description;
                        description.hidden = false;
                    }

                    if (payload.departments.length === 0) {
                        emptyMessage.textContent = 'No active departments are currently available for this college.';
                        emptyMessage.hidden = false;
                        return;
                    }

                    for (const department of payload.departments) {
                        const entry = makeElement('article', 'department-entry');
                        entry.append(makeElement('strong', '', department.department_name));
                        const details = [];
                        if (department.department_code) details.push(String(department.department_code));
                        if (department.capacity !== null && department.capacity !== '') details.push(`Capacity: ${department.capacity}`);
                        if (details.length) entry.append(makeElement('span', 'department-code', details.join(' · ')));
                        departmentGrid.append(entry);
                    }
                } catch (error) {
                    if (requestId !== requestNumber) return;
                    finishLoading();
                    showError(error.message || 'The departments could not be loaded. Please try again.');
                }
            };

            explorer.addEventListener('click', (event) => {
                const streamButton = event.target.closest('[data-stream]');
                if (streamButton) {
                    loadColleges(streamButton.dataset.stream);
                    return;
                }

                const collegeButton = event.target.closest('[data-college-id]');
                if (collegeButton) {
                    loadDepartments(collegeButton.dataset.collegeId);
                    return;
                }

                if (event.target.closest('#back-to-streams')) {
                    requestNumber++;
                    clearMessages();
                    finishLoading();
                    activeStream = '';
                    setView('streams');
                    return;
                }

                if (event.target.closest('#back-to-colleges')) {
                    requestNumber++;
                    clearMessages();
                    finishLoading();
                    setView('colleges');
                }
            });
        });
    </script>
</body>

</html>