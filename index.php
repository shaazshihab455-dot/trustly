<?php
/**
 * Fake News Detection Web Application — Main Entry Point
 */

define('APP_INIT', true);
session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/verifier.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
}

$csrfToken = $_SESSION['csrf_token'];
$hasGeminiKey = defined('GEMINI_API_KEY') && trim((string)GEMINI_API_KEY) !== '';

// Progressive-enhancement fallback if user submits without JavaScript
$submittedInput = '';
$submittedType = 'auto';
$serverResponse = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['content'])) {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (hash_equals($csrfToken, $postedCsrf)) {
        $submittedInput = (string)$_POST['content'];
        $submittedType = (string)($_POST['input_type'] ?? 'auto');
        $serverResponse = perform_verification($submittedInput, $submittedType);
    }
}

$dbError = '';
$connectedDb = '';
$recentChecks = [];
try {
    $pdo = get_db_connection($connectedDb);
    $recentChecks = get_recent_checks($pdo, 15);
} catch (Throwable $e) {
    $dbError = 'Database connection warning: ' . $e->getMessage();
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function score_tone_class(int $score): string
{
    if ($score >= 70) {
        return 'tone-high';
    }
    if ($score >= 42) {
        return 'tone-mid';
    }
    return 'tone-low';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fake News Detection — Claim &amp; Article Verifier</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <header class="site-header">
        <div>
            <h1>Fake News &amp; Claim Verifier</h1>
            <p class="subtitle">Check news claims, articles, website URLs, and podcast links or transcripts against live search and logical analysis.</p>
        </div>
        <div class="header-meta">
            <span id="engineBadge" class="mode-badge <?= $hasGeminiKey ? 'active' : '' ?>">
                <?= $hasGeminiKey ? 'Gemini Search Grounding Active' : 'Python Live Search Mode' ?>
            </span>
            <button type="button" id="toggleSettingsBtn" class="link-btn" aria-expanded="false" aria-controls="settingsPanel">
                API Settings
            </button>
        </div>
    </header>

    <section id="settingsPanel" class="card settings-panel hidden" aria-label="Gemini API Settings">
        <h2>Gemini API Configuration (Optional)</h2>
        <p class="help-text" style="margin-bottom: 10px;">
            Enter a Google Gemini API key to enable Gemini AI with live Google Search Grounding. Leave empty and save to use the built-in Python Live Search &amp; Logic Verifier.
        </p>
        <div class="settings-row">
            <label for="geminiKeyInput" class="hidden">Gemini API Key</label>
            <input type="password" id="geminiKeyInput" placeholder="Paste Gemini API key (AIza...)" autocomplete="off">
            <button type="button" id="saveKeyBtn" class="btn-secondary">Save Key</button>
            <button type="button" id="clearKeyBtn" class="btn-secondary">Clear Key</button>
        </div>
        <p id="settingsFeedback" class="help-text" role="status" aria-live="polite"></p>
    </section>

    <main>
        <section class="card" aria-labelledby="verify-heading">
            <h2 id="verify-heading">Verify a News Claim, Article, or Link</h2>
            <form id="verifyForm" method="post" action="index.php">
                <input type="hidden" name="csrf_token" id="csrfToken" value="<?= e($csrfToken) ?>">

                <div class="form-row">
                    <label for="inputType">Input Type</label>
                    <select id="inputType" name="input_type">
                        <option value="auto" <?= $submittedType === 'auto' ? 'selected' : '' ?>>Auto-Detect (Claim, Article, URL, or Podcast)</option>
                        <option value="claim" <?= $submittedType === 'claim' ? 'selected' : '' ?>>News Claim / Statement</option>
                        <option value="article" <?= $submittedType === 'article' ? 'selected' : '' ?>>News Article Text</option>
                        <option value="url" <?= $submittedType === 'url' ? 'selected' : '' ?>>Website URL</option>
                        <option value="podcast" <?= $submittedType === 'podcast' ? 'selected' : '' ?>>Podcast Link or Transcript</option>
                    </select>
                </div>

                <div class="form-row">
                    <label for="contentInput">News Claim, Article Text, URL, or Podcast Transcript</label>
                    <textarea
                        id="contentInput"
                        name="content"
                        placeholder="Example: &quot;WHO declared coffee prevents all viruses&quot; or paste an article excerpt, website URL (https://...), or podcast transcript..."
                        required
                    ><?= e($submittedInput) ?></textarea>
                    <p class="help-text">Scope: Only news claims, articles, URLs, and factual statements are evaluated.</p>
                </div>

                <div class="form-actions">
                    <button type="submit" id="verifyBtn" class="btn-primary">Verify</button>
                    <button type="button" id="clearBtn" class="btn-secondary">Clear</button>
                    <span id="loadingNote" class="status-note hidden" role="status" aria-live="polite">
                        Cross-referencing live sources and checking logic...
                    </span>
                </div>
            </form>
        </section>

        <section id="resultSection" class="card <?= $serverResponse === null ? 'hidden' : '' ?>" aria-live="polite" aria-label="Verification Result">
            <h2>Verification Result</h2>
            <div id="resultBody">
                <?php if (is_array($serverResponse)): ?>
                    <?php if (empty($serverResponse['ok'])): ?>
                        <div class="notice-box error"><?= e((string)($serverResponse['error'] ?? 'Verification error.')) ?></div>
                    <?php elseif (empty($serverResponse['in_scope'])): ?>
                        <div class="notice-box"><?= e((string)($serverResponse['message'] ?? OUT_OF_SCOPE_MESSAGE)) ?></div>
                    <?php else:
                        $res = $serverResponse['result'];
                        $score = (int)($res['accuracy_percent'] ?? 50);
                        $tone = score_tone_class($score);
                    ?>
                        <div class="result-header">
                            <div class="score-block">
                                <span class="score-value <?= $tone ?>"><?= $score ?>%</span>
                                <span class="verdict-pill <?= $tone ?>"><?= e((string)($res['verdict'] ?? '')) ?></span>
                            </div>
                            <span class="type-tag"><?= e((string)($res['input_type'] ?? 'claim')) ?></span>
                        </div>
                        <div class="progress-track" aria-label="Accuracy possibility percentage">
                            <div class="progress-fill <?= $tone ?>" style="width: <?= $score ?>%"></div>
                        </div>
                        <h3 class="section-heading">Explanation &amp; Evidence</h3>
                        <p class="explanation-text"><?= e((string)($res['explanation'] ?? '')) ?></p>

                        <?php if (!empty($res['logic_checks'])): ?>
                            <h3 class="section-heading">Logical &amp; Consistency Checks</h3>
                            <ul class="clean-list">
                                <?php foreach ($res['logic_checks'] as $checkItem): ?>
                                    <li><?= e((string)$checkItem) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>

                        <?php if (!empty($res['credible_sources'])): ?>
                            <h3 class="section-heading">Credible Sources for Further Reading</h3>
                            <ul class="source-list">
                                <?php foreach ($res['credible_sources'] as $src): ?>
                                    <li class="source-item">
                                        <a href="<?= e((string)$src['url']) ?>" target="_blank" rel="noopener noreferrer">
                                            <?= e((string)$src['title']) ?>
                                        </a>
                                        <span class="source-meta"><?= e((string)($src['publisher'] ?? '')) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>

                        <?php if (!empty($res['fact_check_suggestions'])): ?>
                            <h3 class="section-heading">External Fact-Check Possibilities</h3>
                            <ul class="source-list">
                                <?php foreach ($res['fact_check_suggestions'] as $fc): ?>
                                    <li class="source-item">
                                        <a href="<?= e((string)$fc['url']) ?>" target="_blank" rel="noopener noreferrer">
                                            <?= e((string)$fc['name']) ?>
                                        </a>
                                        <span class="source-meta"><?= e((string)($fc['note'] ?? '')) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>

        <section class="card" aria-labelledby="history-heading">
            <h2 id="history-heading">Recent Verification History</h2>
            <?php if ($dbError !== ''): ?>
                <div class="notice-box error"><?= e($dbError) ?></div>
            <?php endif; ?>

            <div id="historyContainer">
                <?php if (count($recentChecks) === 0): ?>
                    <p class="status-note">No verification checks recorded yet. Submit a claim, article, or link above to begin.</p>
                <?php else: ?>
                    <div class="history-list">
                        <?php foreach ($recentChecks as $row):
                            $score = (int)$row['score_percent'];
                            $tone = score_tone_class($score);
                            $parsed = $row['parsed_summary'];
                            $preview = mb_strimwidth((string)$row['input_value'], 0, 180, '...');
                        ?>
                            <article class="history-item">
                                <div class="history-top">
                                    <div>
                                        <span class="type-tag"><?= e((string)$row['input_type']) ?></span>
                                        <strong class="<?= $tone ?>" style="margin-left: 8px;">
                                            <?= $score ?>% Accuracy
                                            <?= $parsed['verdict'] !== '' ? '— ' . e($parsed['verdict']) : '' ?>
                                        </strong>
                                    </div>
                                    <time class="history-date" datetime="<?= e((string)$row['created_at']) ?>">
                                        <?= e((string)$row['created_at']) ?>
                                    </time>
                                </div>
                                <p class="history-input"><?= e($preview) ?></p>
                                <?php if ($parsed['explanation'] !== ''): ?>
                                    <p class="history-summary"><?= e($parsed['explanation']) ?></p>
                                <?php endif; ?>
                                <?php if (!empty($parsed['logic_checks']) || !empty($parsed['credible_sources'])): ?>
                                    <details class="history-details">
                                        <summary>View logic checks &amp; sources</summary>
                                        <?php if (!empty($parsed['logic_checks'])): ?>
                                            <ul class="clean-list" style="margin-top: 8px;">
                                                <?php foreach ($parsed['logic_checks'] as $lc): ?>
                                                    <li><?= e((string)$lc) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                        <?php if (!empty($parsed['credible_sources'])): ?>
                                            <ul class="clean-list" style="margin-top: 8px;">
                                                <?php foreach ($parsed['credible_sources'] as $src): ?>
                                                    <li>
                                                        <a href="<?= e((string)($src['url'] ?? '#')) ?>" target="_blank" rel="noopener noreferrer">
                                                            <?= e((string)($src['title'] ?? $src['url'] ?? 'Source')) ?>
                                                        </a>
                                                        <?php if (!empty($src['publisher'])): ?>
                                                            (<?= e((string)$src['publisher']) ?>)
                                                        <?php endif; ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </details>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>
</div>

<script>
(function () {
    const verifyForm = document.getElementById('verifyForm');
    const contentInput = document.getElementById('contentInput');
    const inputTypeSelect = document.getElementById('inputType');
    const verifyBtn = document.getElementById('verifyBtn');
    const clearBtn = document.getElementById('clearBtn');
    const loadingNote = document.getElementById('loadingNote');
    const resultSection = document.getElementById('resultSection');
    const resultBody = document.getElementById('resultBody');
    const historyContainer = document.getElementById('historyContainer');
    const csrfToken = document.getElementById('csrfToken').value;

    const toggleSettingsBtn = document.getElementById('toggleSettingsBtn');
    const settingsPanel = document.getElementById('settingsPanel');
    const geminiKeyInput = document.getElementById('geminiKeyInput');
    const saveKeyBtn = document.getElementById('saveKeyBtn');
    const clearKeyBtn = document.getElementById('clearKeyBtn');
    const settingsFeedback = document.getElementById('settingsFeedback');
    const engineBadge = document.getElementById('engineBadge');

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function toneClass(score) {
        if (score >= 70) return 'tone-high';
        if (score >= 42) return 'tone-mid';
        return 'tone-low';
    }

    function renderResult(data) {
        resultSection.classList.remove('hidden');

        if (!data || !data.ok) {
            resultBody.innerHTML =
                '<div class="notice-box error">' +
                escapeHtml((data && data.error) || 'Verification failed. Please try again.') +
                '</div>';
            return;
        }

        if (!data.in_scope) {
            resultBody.innerHTML =
                '<div class="notice-box">' +
                escapeHtml(data.message || 'This feature is not available here. Please enter a news claim, article, or link to verify.') +
                '</div>';
            return;
        }

        const r = data.result || {};
        const score = Number.isFinite(Number(r.accuracy_percent)) ? Math.max(0, Math.min(100, Math.round(Number(r.accuracy_percent)))) : 50;
        const tone = toneClass(score);

        let html = '';

        if (r.notice) {
            html += '<div class="notice-box warning" style="margin-bottom:12px;">' + escapeHtml(r.notice) + '</div>';
        }
        if (r.db_warning) {
            html += '<div class="notice-box warning" style="margin-bottom:12px;">' + escapeHtml(r.db_warning) + '</div>';
        }

        html += '<div class="result-header">' +
            '<div class="score-block">' +
                '<span class="score-value ' + tone + '">' + score + '%</span>' +
                '<span class="verdict-pill ' + tone + '">' + escapeHtml(r.verdict || '') + '</span>' +
            '</div>' +
            '<span class="type-tag">' + escapeHtml(r.input_type || 'claim') + '</span>' +
        '</div>';

        html += '<div class="progress-track" aria-label="Accuracy possibility percentage">' +
            '<div class="progress-fill ' + tone + '" style="width:' + score + '%"></div>' +
        '</div>';

        if (r.extracted_title) {
            html += '<p class="help-text" style="margin-bottom:10px;"><strong>Extracted Title:</strong> ' + escapeHtml(r.extracted_title) + '</p>';
        }

        html += '<h3 class="section-heading">Explanation &amp; Evidence</h3>';
        html += '<p class="explanation-text">' + escapeHtml(r.explanation || '') + '</p>';

        if (Array.isArray(r.logic_checks) && r.logic_checks.length > 0) {
            html += '<h3 class="section-heading">Logical &amp; Consistency Checks</h3><ul class="clean-list">';
            for (const item of r.logic_checks) {
                html += '<li>' + escapeHtml(item) + '</li>';
            }
            html += '</ul>';
        }

        if (Array.isArray(r.credible_sources) && r.credible_sources.length > 0) {
            html += '<h3 class="section-heading">Credible Sources for Further Reading</h3><ul class="source-list">';
            for (const src of r.credible_sources) {
                if (!src || !src.url) continue;
                html += '<li class="source-item">' +
                    '<a href="' + escapeHtml(src.url) + '" target="_blank" rel="noopener noreferrer">' +
                    escapeHtml(src.title || src.url) +
                    '</a>' +
                    (src.publisher ? '<span class="source-meta">' + escapeHtml(src.publisher) + '</span>' : '') +
                '</li>';
            }
            html += '</ul>';
        }

        if (Array.isArray(r.fact_check_suggestions) && r.fact_check_suggestions.length > 0) {
            html += '<h3 class="section-heading">External Fact-Check Possibilities</h3><ul class="source-list">';
            for (const fc of r.fact_check_suggestions) {
                if (!fc || !fc.url) continue;
                html += '<li class="source-item">' +
                    '<a href="' + escapeHtml(fc.url) + '" target="_blank" rel="noopener noreferrer">' +
                    escapeHtml(fc.name || fc.url) +
                    '</a>' +
                    (fc.note ? '<span class="source-meta">' + escapeHtml(fc.note) + '</span>' : '') +
                '</li>';
            }
            html += '</ul>';
        }

        if (r.engine) {
            html += '<p class="meta-footer">Verified by: ' + escapeHtml(r.engine) + '</p>';
        }

        resultBody.innerHTML = html;
    }

    function renderHistory(checks) {
        if (!Array.isArray(checks) || checks.length === 0) {
            historyContainer.innerHTML = '<p class="status-note">No verification checks recorded yet. Submit a claim, article, or link above to begin.</p>';
            return;
        }

        let html = '<div class="history-list">';
        for (const row of checks) {
            const score = Number(row.score_percent) || 0;
            const tone = toneClass(score);
            const parsed = row.parsed_summary || {};
            const inputStr = String(row.input_value || '');
            const preview = inputStr.length > 180 ? inputStr.slice(0, 177) + '...' : inputStr;
            const verdict = parsed.verdict ? ' — ' + parsed.verdict : '';

            html += '<article class="history-item">' +
                '<div class="history-top">' +
                    '<div>' +
                        '<span class="type-tag">' + escapeHtml(row.input_type || 'claim') + '</span>' +
                        '<strong class="' + tone + '" style="margin-left:8px;">' + score + '% Accuracy' + escapeHtml(verdict) + '</strong>' +
                    '</div>' +
                    '<time class="history-date">' + escapeHtml(row.created_at || '') + '</time>' +
                '</div>' +
                '<p class="history-input">' + escapeHtml(preview) + '</p>' +
                (parsed.explanation ? '<p class="history-summary">' + escapeHtml(parsed.explanation) + '</p>' : '');

            const hasLogic = Array.isArray(parsed.logic_checks) && parsed.logic_checks.length > 0;
            const hasSources = Array.isArray(parsed.credible_sources) && parsed.credible_sources.length > 0;

            if (hasLogic || hasSources) {
                html += '<details class="history-details"><summary>View logic checks &amp; sources</summary>';
                if (hasLogic) {
                    html += '<ul class="clean-list" style="margin-top:8px;">';
                    for (const lc of parsed.logic_checks) {
                        html += '<li>' + escapeHtml(lc) + '</li>';
                    }
                    html += '</ul>';
                }
                if (hasSources) {
                    html += '<ul class="clean-list" style="margin-top:8px;">';
                    for (const src of parsed.credible_sources) {
                        if (!src || !src.url) continue;
                        html += '<li><a href="' + escapeHtml(src.url) + '" target="_blank" rel="noopener noreferrer">' +
                            escapeHtml(src.title || src.url) + '</a>' +
                            (src.publisher ? ' (' + escapeHtml(src.publisher) + ')' : '') +
                            '</li>';
                    }
                    html += '</ul>';
                }
                html += '</details>';
            }

            html += '</article>';
        }
        html += '</div>';
        historyContainer.innerHTML = html;
    }

    verifyForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        const content = contentInput.value.trim();
        if (!content) {
            contentInput.focus();
            return;
        }

        verifyBtn.disabled = true;
        verifyBtn.textContent = 'Verifying...';
        loadingNote.classList.remove('hidden');

        try {
            const resp = await fetch('api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'verify',
                    csrf_token: csrfToken,
                    input_type: inputTypeSelect.value,
                    content: content
                })
            });
            const data = await resp.json();
            renderResult(data);
            if (Array.isArray(data.checks)) {
                renderHistory(data.checks);
            }
        } catch (err) {
            renderResult({ ok: false, error: 'Request failed. Make sure Apache and MySQL are running.' });
        } finally {
            verifyBtn.disabled = false;
            verifyBtn.textContent = 'Verify';
            loadingNote.classList.add('hidden');
        }
    });

    clearBtn.addEventListener('click', function () {
        contentInput.value = '';
        inputTypeSelect.value = 'auto';
        contentInput.focus();
    });

    toggleSettingsBtn.addEventListener('click', function () {
        const isHidden = settingsPanel.classList.toggle('hidden');
        toggleSettingsBtn.setAttribute('aria-expanded', String(!isHidden));
    });

    async function updateApiKey(keyValue) {
        settingsFeedback.textContent = 'Saving...';
        try {
            const resp = await fetch('api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'save_key',
                    csrf_token: csrfToken,
                    gemini_api_key: keyValue
                })
            });
            const data = await resp.json();
            if (!data.ok) {
                settingsFeedback.textContent = data.error || 'Could not update key.';
                return;
            }
            settingsFeedback.textContent = data.message || 'Saved.';
            if (data.configured) {
                engineBadge.textContent = 'Gemini Search Grounding Active';
                engineBadge.classList.add('active');
                geminiKeyInput.value = '';
            } else {
                engineBadge.textContent = 'Python Live Search Mode';
                engineBadge.classList.remove('active');
            }
        } catch (err) {
            settingsFeedback.textContent = 'Failed to save API key.';
        }
    }

    saveKeyBtn.addEventListener('click', function () {
        updateApiKey(geminiKeyInput.value.trim());
    });

    clearKeyBtn.addEventListener('click', function () {
        geminiKeyInput.value = '';
        updateApiKey('');
    });
})();
</script>
</body>
</html>
