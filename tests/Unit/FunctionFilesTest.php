<?php

use Composer\Autoload\ClassLoader;
use Laravel\Surveyor\Support\Util;

it('does not load a file of functions again to look for a class of the same name', function () {
    $directory = sys_get_temp_dir().'/surveyor_'.bin2hex(random_bytes(6));
    mkdir($directory);
    file_put_contents($directory.'/Greetings.php', '<?php namespace Acme\\Phrases; function hello() { return "hi"; }');
    file_put_contents($directory.'/Letter.php', '<?php namespace Acme\\Phrases; class Letter {}');

    $loader = new ClassLoader($directory);
    $loader->addPsr4('Acme\\Phrases\\', $directory);
    $loader->register();

    try {
        require_once $directory.'/Greetings.php';

        expect(Util::isClassOrInterface('Acme\\Phrases\\Greetings'))->toBeFalse()
            ->and(Util::isClassOrInterface('Acme\\Phrases\\Letter'))->toBeTrue();
    } finally {
        $loader->unregister();
        array_map(unlink(...), glob($directory.'/*.php'));
        rmdir($directory);
    }
});

it('knows an empty name is no class', function () {
    expect(Util::isClassOrInterface(''))->toBeFalse()
        ->and(Util::isClassOrInterface('\\'))->toBeFalse();
});
