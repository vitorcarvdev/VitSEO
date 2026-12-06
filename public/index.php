<?php

declare(strict_types=1);

use VitSeo\Analysis\AuditException;
use VitSeo\Analysis\FocusKeywordAnalyzer;
use VitSeo\Support\OfficialData;
use VitSeo\Support\ReportUi;
use VitSeo\Support\View;

require dirname(__DIR__) . '/bootstrap.php';

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$view = new View();
$error = null;
$urlValue = '';
$keywordValue = '';
$pagespeedValue = true;
$crawlValue = true;
$officialValue = OfficialData::fromInput([]);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $urlValue = trim((string) ($_POST['url'] ?? ''));
    $keywordValue = FocusKeywordAnalyzer::clean((string) ($_POST['keyword'] ?? ''));
    $pagespeedValue = isset($_POST['pagespeed']);
    $crawlValue = isset($_POST['crawl']);
    $officialValue = OfficialData::fromInput(is_array($_POST['official'] ?? null) ? $_POST['official'] : []);
    $token = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['csrf'], $token)) {
        $error = [
            'code' => 'invalid_url',
            'title' => 'Solicitação expirada',
            'message' => 'Atualize a página e envie a URL novamente.',
        ];
    } elseif ($urlValue === '') {
        $error = [
            'code' => 'invalid_url',
            'title' => 'URL inválida',
            'message' => 'Informe uma URL http ou https.',
        ];
    } else {
        try {
            set_time_limit(240);
            $report = vitseo_auditor()->audit($urlValue, $keywordValue, ['pagespeed' => $pagespeedValue, 'crawl' => $crawlValue, 'official' => $officialValue]);
            $view->render('report', [
                'title' => $report->domain,
                'report' => $report,
                'csrf' => $_SESSION['csrf'],
                'previous' => ReportUi::decodeSnapshot((string) ($_POST['prev'] ?? '')),
            ]);
            exit;
        } catch (AuditException $exception) {
            $error = vitseo_error_view($exception);
        } catch (Throwable $exception) {
            error_log('VitSEO: ' . $exception->getMessage());
            $error = [
                'code' => 'network',
                'title' => 'Falha na análise',
                'message' => 'Não foi possível concluir a análise desta URL.',
            ];
        }
    }
}

$view->render('home', [
    'title' => 'Analise um site',
    'error' => $error,
    'urlValue' => $urlValue,
    'keywordValue' => $keywordValue,
    'pagespeedValue' => $pagespeedValue,
    'crawlValue' => $crawlValue,
    'officialValue' => $officialValue,
    'csrf' => $_SESSION['csrf'],
]);
