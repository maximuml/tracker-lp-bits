<?php

/**
 * larastan's bundled stubs/common/MorphTo.stub declares BelongsTo with only
 * two templates (TRelatedModel, TDeclaringModel), while laravel/framework
 * 13.50 added the covariant TResult template. The mismatch makes every
 * BelongsTo docblock unwritable: the 2-param form mismatches inference and
 * the 3-param form errors on the template count. Until larastan ships the
 * corrected stub, rewrite it in place after every composer install/update.
 * The script is idempotent and turns itself into a no-op once upstream is
 * fixed or larastan is absent.
 */
$stubPath = __DIR__.'/../vendor/larastan/larastan/stubs/common/MorphTo.stub';

if (! file_exists($stubPath)) {
    exit(0);
}

$contents = file_get_contents($stubPath);

if ($contents === false) {
    exit(0);
}

$broken = <<<'EOT'
/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends Relation<TRelatedModel, TDeclaringModel, ?TRelatedModel>
 */
class BelongsTo extends Relation {}
EOT;

if (! str_contains($contents, $broken)) {
    exit(0);
}

$patched = <<<'EOT'
/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template-covariant TResult of TRelatedModel|null = TRelatedModel|null
 *
 * @extends Relation<TRelatedModel, TDeclaringModel, TResult>
 */
class BelongsTo extends Relation {}
EOT;

file_put_contents($stubPath, str_replace($broken, $patched, $contents));

echo "patched larastan BelongsTo stub for Laravel 13.50 TResult\n";
