<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

$requiredFiles = [
    'setup.php',
    'hook.php',
    'plugin.xml',
    'src/Controller/PhonebgController.php',
    'src/Model/Phone.php',
    'src/Service/Background.php',
    'src/Service/Config.php',
    'src/Service/Paths.php',
    'templates/config_form.html.twig',
    'templates/phone_tab.html.twig',
    'locales/phonebg.pot',
    'locales/es_MX.po',
    'locales/fr_FR.po',
    'fonts/DejaVuSans.ttf',
];

foreach ($requiredFiles as $relativePath) {
    if (!is_file($root . '/' . $relativePath)) {
        $errors[] = 'Missing required plugin file: ' . $relativePath;
    }
}

$metadata = simplexml_load_file($root . '/plugin.xml');
if ($metadata === false) {
    $errors[] = 'plugin.xml is not valid XML.';
} else {
    if ((string) $metadata->key !== 'phonebg') {
        $errors[] = 'plugin.xml must declare the phonebg plugin key.';
    }

    $compatibility = [];
    foreach ($metadata->versions->version as $version) {
        foreach ($version->compatibility as $entry) {
            $compatibility[] = (string) $entry;
        }
    }

    if (!in_array('~11.0', $compatibility, true) || !in_array('~12.0', $compatibility, true)) {
        $errors[] = 'Marketplace metadata must retain GLPI 11 and GLPI 12 compatibility.';
    }

    $setup = file_get_contents($root . '/setup.php');
    if (!is_string($setup)
        || preg_match(
            "/define\s*\(\s*['\"]PLUGIN_PHONEBG_VERSION['\"]\s*,\s*['\"]([^'\"]+)['\"]\s*\)/",
            $setup,
            $matches
        ) !== 1) {
        $errors[] = 'Unable to read PLUGIN_PHONEBG_VERSION from setup.php.';
    } else {
        $setupVersion = $matches[1];
        $marketplaceVersion = isset($metadata->versions->version[0]->num)
            ? (string) $metadata->versions->version[0]->num
            : '';

        if ($setupVersion !== $marketplaceVersion) {
            $errors[] = 'setup.php and plugin.xml versions do not match.';
        }
    }
}

$sourceDirectory = $root . '/src';
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    $relativePath = substr($file->getPathname(), strlen($sourceDirectory) + 1);
    $directory = str_replace('/', '\\', dirname($relativePath));
    $expectedNamespace = 'GlpiPlugin\\Phonebg'
        . ($directory === '.' ? '' : '\\' . $directory);
    $contents = file_get_contents($file->getPathname());

    if (!is_string($contents)
        || preg_match('/^namespace\s+([^;]+);/m', $contents, $matches) !== 1) {
        $errors[] = 'Missing namespace declaration: src/' . $relativePath;
        continue;
    }

    if (trim($matches[1]) !== $expectedNamespace) {
        $errors[] = sprintf(
            'PSR-4 namespace mismatch in src/%s: expected %s, found %s.',
            $relativePath,
            $expectedNamespace,
            trim($matches[1])
        );
    }
}


// Keep the GLPI pages compatible with CSP before declaring csp_compliant.
$setupContents = file_get_contents($root . '/setup.php');
if (!is_string($setupContents)
    || preg_match('~["\x27]csp_compliant["\x27]\s*=>\s*true\b~', $setupContents) !== 1) {
    $errors[] = 'setup.php must declare csp_compliant as the boolean true value.';
}

$cspFiles = [];
foreach (['setup.php', 'hook.php'] as $relativePath) {
    $cspFiles[$relativePath] = $root . '/' . $relativePath;
}

foreach (['src', 'templates', 'js'] as $directory) {
    $directoryPath = $root . '/' . $directory;
    if (!is_dir($directoryPath)) {
        continue;
    }

    $cspIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directoryPath, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($cspIterator as $file) {
        if ($file->isFile() && in_array($file->getExtension(), ['php', 'twig', 'js'], true)) {
            $cspFiles[substr($file->getPathname(), strlen($root) + 1)] = $file->getPathname();
        }
    }
}

$cspChecks = [
    'inline event handler attribute' => '~<[a-z][^>]*\bon[a-z][a-z0-9_-]*\s*=\s*["\x27]~i',
    'dynamically generated event handler' => '~(?:setAttribute|setAttributeNS|\.attr)\s*\(\s*(["\x27])on[a-z0-9_-]+\1~i',
    'deprecated or handler-generating GLPI option' => '~\b(?:on_change|onclick|confirmaction)\b|Html::(?:addConfirmationOnAction|getConfirmationOnActionScript|link)\s*\(~i',
    'javascript URL' => '~javascript\s*:~i',
    'jQuery globalEval' => '~\$\s*\.globalEval\s*\(~i',
];

foreach ($cspFiles as $relativePath => $absolutePath) {
    $contents = file_get_contents($absolutePath);
    if (!is_string($contents)) {
        $errors[] = 'Unable to read CSP validation target: ' . $relativePath;
        continue;
    }

    foreach ($cspChecks as $description => $pattern) {
        if (preg_match($pattern, $contents) === 1) {
            $errors[] = sprintf('CSP check failed (%s) in %s.', $description, $relativePath);
        }
    }

    if (preg_match_all('~<script\b([^>]*)>~i', $contents, $scriptTags) > 0) {
        foreach ($scriptTags[1] as $attributes) {
            if (preg_match('~\bnonce\s*=\s*(?:"\{\{\s*csp_nonce\(\)\s*\}\}"|\x27\{\{\s*csp_nonce\(\)\s*\}\}\x27)~i', $attributes) !== 1) {
                $errors[] = 'Script element without csp_nonce() in ' . $relativePath . '.';
            }
        }
    }

    if (preg_match('~document\.createElement\s*\(\s*(["\x27])script\1\s*\)~i', $contents) === 1) {
        $errors[] = 'Dynamic script elements require CFG_GLPI.csp_nonce in ' . $relativePath . '.';
    }
}

foreach (['templates/config_form.html.twig', 'templates/phone_tab.html.twig'] as $templatePath) {
    $templateContents = file_get_contents($root . '/' . $templatePath);
    if (!is_string($templateContents) || !str_contains($templateContents, '{{ js_tag|raw }}')) {
        $errors[] = $templatePath . ' must render the CSP-aware script tag from GLPI.';
    }
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, '[FAIL] ' . $error . PHP_EOL);
    }

    exit(1);
}

echo "Plugin metadata, required files, and PSR-4 namespaces are valid.\n";
