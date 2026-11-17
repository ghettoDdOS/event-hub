<?php

declare(strict_types=1);

// Research only: execute the unmodified vendor installer in CLI and inspect its form.
// Raw output/state stay in the disposable site volume, outside the repository.
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/index.php';
$_SERVER['HTTP_HOST'] = 'cms.scaffold-bitrix-cms.test';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['SERVER_SOFTWARE'] = 'CLI installation research';
session_id('eventhubscaffoldbitrixcmsgate');
$_COOKIE[session_name()] = session_id();
session_start();
$_SESSION['session_check'] = 'Y';
session_write_close();

$statePath = '/var/www/html/.gate-state.json';
$state = is_file($statePath) ? json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR) : [];
$action = $argv[1] ?? 'auto';
$step = $state['CurrentStepID'] ?? 'welcome';
if ($action === 'auto' && $step === 'select_wizard') {
    echo "CORE_INSTALL_STAGES_COMPLETE\n";
    exit(0);
}
if ($action === 'auto') {
    $action = match ($step) {
        'create_database' => 'database',
        'create_admin' => 'admin',
        'welcome' => $state === [] ? '{}' : '{"StepNext":"Y"}',
        'agreement' => '{"StepNext":"Y","__wiz_agree_license":"Y"}',
        'check_license_key' => '{"StepNext":"Y","__wiz_lic_key_variant":""}',
        'requirements' => '{"StepNext":"Y"}',
        'create_modules', 'update_modules' => '{}',
        default => throw new RuntimeException('Unexpected installer step: ' . $step),
    };
}
$overrides = $action === 'database' ? [
    'StepNext' => 'Y',
    '__wiz_host' => 'db',
    '__wiz_user' => 'cms_gate',
    '__wiz_password' => getenv('CMS_GATE_DB_PASSWORD'),
    '__wiz_database' => 'cms_gate',
    '__wiz_create_user' => 'N',
    '__wiz_create_database' => 'N',
    '__wiz_file_access_perms' => '0644',
    '__wiz_folder_access_perms' => '0755',
] : ($action === 'admin' ? [
    'StepNext' => 'Y',
    '__wiz_login' => 'cms_gate_admin',
    '__wiz_admin_password' => getenv('CMS_GATE_ADMIN_PASSWORD'),
    '__wiz_admin_password_confirm' => getenv('CMS_GATE_ADMIN_PASSWORD'),
    '__wiz_email' => 'cms-gate@example.test',
    '__wiz_user_name' => 'CMS',
    '__wiz_user_surname' => 'Gate',
] : json_decode($action, true, flags: JSON_THROW_ON_ERROR));
$_REQUEST = $_POST = array_replace($state, $overrides);
$_SERVER['REQUEST_METHOD'] = $_POST === [] ? 'GET' : 'POST';
ob_start();
register_shutdown_function(static function () use ($statePath): void {
    $html = ob_get_clean();
    file_put_contents('/var/www/html/.gate-last.html', $html);

    if (str_contains($html, '[response]')) {
        $next = $_REQUEST;
        foreach (['nextStep', 'nextStepStage'] as $field) {
            if (preg_match("/'" . $field . "'\\s*:\\s*'([a-zA-Z0-9_.-]*)'/", $html, $match)) {
                $next['__wiz_' . $field] = $match[1];
            }
        }
        file_put_contents($statePath, json_encode($next, JSON_THROW_ON_ERROR));
        chmod($statePath, 0600);
        if (str_contains($html, 'ShowError')) {
            fwrite(STDERR, "Vendor installer failed; inspect .gate-last.html locally (may contain secrets).\n");
            exit(1);
        }
        echo 'Module stage: ' . ($next['__wiz_nextStep'] ?? '?') . '/' . ($next['__wiz_nextStepStage'] ?? '?') . PHP_EOL;
        return;
    }

    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $next = [];
    foreach ($dom->getElementsByTagName('input') as $input) {
        $name = $input->getAttribute('name');
        $type = $input->getAttribute('type');
        if ($name === '' || in_array($type, ['submit', 'button'], true)) {
            continue;
        }
        if (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked')) {
            continue;
        }
        $next[$name] = $input->getAttribute('value');
    }
    file_put_contents($statePath, json_encode($next, JSON_THROW_ON_ERROR));
    chmod($statePath, 0600);
    echo 'CurrentStepID: ' . ($next['CurrentStepID'] ?? 'none') . PHP_EOL;
    echo 'NextStepID: ' . ($next['NextStepID'] ?? 'none') . PHP_EOL;
    if (!isset($next['CurrentStepID'])) {
        fwrite(STDERR, "Installer did not return a known form; inspect local .gate-last.html.\n");
        exit(1);
    }
    foreach ((new DOMXPath($dom))->query('//*[contains(@class,"error")]') as $error) {
        echo 'Installer message: ' . trim($error->textContent) . PHP_EOL;
    }
});
require '/var/www/html/index.php';
