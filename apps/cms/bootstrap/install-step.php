<?php

declare(strict_types=1);

// Adapter for this checksum-pinned vendor wizard. No browser, modified core or prebuilt DB.
// One process per step is required because vendor wizard AJAX actions call exit().
if (getenv('CMS_ACCEPT_LICENSE') !== 'yes') {
    fwrite(STDERR, "Explicit vendor license acceptance is required\n");
    exit(1);
}
umask(0077);
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/index.php';
$_SERVER['HTTP_HOST'] = getenv('CMS_HOST');
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['SERVER_SOFTWARE'] = 'CLI unattended installation';
session_id('eventhubcmsinstaller');
$_COOKIE[session_name()] = session_id();
session_start();
$_SESSION['session_check'] = 'Y';
session_write_close();

$statePath = '/var/lib/eventhub-cms/install-state.json';
$state = is_file($statePath) ? json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR) : [];
$step = $state['CurrentStepID'] ?? 'welcome';
if ($step === 'select_wizard') {
    echo "CORE_INSTALL_STAGES_COMPLETE\n";
    exit(0);
}
$overrides = match ($step) {
    'welcome' => $state === [] ? [] : ['StepNext' => 'Y'],
    'agreement' => ['StepNext' => 'Y', '__wiz_agree_license' => 'Y'],
    'check_license_key' => ['StepNext' => 'Y', '__wiz_lic_key_variant' => ''],
    'requirements' => ['StepNext' => 'Y'],
    'create_modules', 'update_modules' => [],
    'create_database' => [
        'StepNext' => 'Y',
        '__wiz_host' => getenv('CMS_DB_HOST'),
        '__wiz_user' => getenv('CMS_DB_USER'),
        '__wiz_password' => getenv('CMS_DB_PASSWORD'),
        '__wiz_database' => getenv('CMS_DB_NAME'),
        '__wiz_create_user' => 'N',
        '__wiz_create_database' => 'N',
        '__wiz_file_access_perms' => '0644',
        '__wiz_folder_access_perms' => '0755',
    ],
    'create_admin' => [
        'StepNext' => 'Y',
        '__wiz_login' => getenv('CMS_ADMIN_LOGIN'),
        '__wiz_admin_password' => getenv('CMS_ADMIN_PASSWORD'),
        '__wiz_admin_password_confirm' => getenv('CMS_ADMIN_PASSWORD'),
        '__wiz_email' => getenv('CMS_ADMIN_EMAIL'),
        '__wiz_user_name' => 'CMS',
        '__wiz_user_surname' => 'Administrator',
    ],
    default => throw new RuntimeException('Unsupported vendor installation step'),
};
$_REQUEST = $_POST = array_replace($state, $overrides);
$_SERVER['REQUEST_METHOD'] = $_POST === [] ? 'GET' : 'POST';
ob_start();
register_shutdown_function(static function () use ($statePath, $state): void {
    $html = ob_get_clean();
    file_put_contents('/var/lib/eventhub-cms/install-last.html', $html);
    if (error_get_last() !== null && in_array(error_get_last()['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "Vendor installer failed; protected diagnostics in cms-state, no automatic reset\n");
        exit(1);
    }
    if (str_contains($html, '[response]')) {
        if (str_contains($html, 'ShowError')) {
            fwrite(STDERR, "Vendor module installation failed; inspect protected install-last.html\n");
            exit(1);
        }
        $next = $_REQUEST;
        foreach (['nextStep', 'nextStepStage'] as $field) {
            if (preg_match("/'" . $field . "'\\s*:\\s*'([a-zA-Z0-9_.-]*)'/", $html, $match)) {
                $next['__wiz_' . $field] = $match[1];
            }
        }
    } else {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $next = [];
        foreach ($dom->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            $type = $input->getAttribute('type');
            if ($name === '' || in_array($type, ['submit', 'button'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }
            $next[$name] = $input->getAttribute('value');
        }
        if (!isset($next['CurrentStepID'])) {
            fwrite(STDERR, "Vendor installer returned an unknown form; preserve volumes for diagnosis\n");
            exit(1);
        }
    }
    if ($next === $state && !str_contains($html, '[response]')) {
        fwrite(STDERR, "Vendor installer did not advance; inspect protected diagnostics, no automatic retry/reset\n");
        exit(1);
    }
    file_put_contents($statePath, json_encode($next, JSON_THROW_ON_ERROR));
    echo 'Installer: ' . ($next['CurrentStepID'] ?? 'module') . '/' . ($next['__wiz_nextStep'] ?? '') . PHP_EOL;
});
require '/var/www/html/index.php';
