<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRules([
        '@PSR12' => true,
        'array_syntax' => ['syntax' => 'short'],
        'array_indentation' => true,
        'binary_operator_spaces' => true,
        'blank_line_before_statement' => ['statements' => ['return']],
        'cast_spaces' => ['space' => 'single'],
        'concat_space' => ['spacing' => 'one'],
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'single_import_per_statement' => ['group_to_single_imports' => true],
        'single_quote' => true,
        'whitespace_after_comma_in_array' => true,
        'unary_operator_spaces' => true,
        'yoda_style' => ['equal' => false, 'identical' => false, 'less_and_greater' => false],
    ])
    ->setFinder((new Finder())->in([__DIR__ . '/bin', __DIR__ . '/config', __DIR__ . '/src', __DIR__ . '/public', __DIR__ . '/tests']))
    ->setCacheFile(__DIR__ . '/var/php-cs-fixer.cache');
