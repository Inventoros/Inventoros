<?php

declare(strict_types=1);

namespace App\Compatibility;

use Composer\Autoload\ClassLoader;

/**
 * Keeps the class names of 2.x working after the move to App\Domains.
 *
 * A class and its 2.x name are one class (class_alias), so imports, type
 * hints, instanceof, catch and unserialize() of a queued job all accept
 * either. What PHP sees as plain strings is covered elsewhere: the container
 * and event names by Application, stored model names by the morph map.
 *
 * There is no plan to remove the 2.x names.
 */
final class ClassNames
{
    /** @var array<class-string, class-string>|null */
    private static ?array $previous = null;

    /** @var array<class-string, class-string>|null */
    private static ?array $current = null;

    private static bool $registered = false;

    /**
     * Every moved class: where it lives now => its 2.x name.
     *
     * @return array<class-string, class-string>
     */
    public static function all(): array
    {
        return self::$previous ??= require __DIR__.'/class-names.php';
    }

    /**
     * Where a class lives now. Names that never moved (and any other string)
     * come back unchanged.
     */
    public static function current(string $class): string
    {
        self::$current ??= array_flip(self::all());

        return self::$current[$class] ?? $class;
    }

    /**
     * The 2.x name of a class: the one stored in the database and returned by
     * the API. Names that never moved come back unchanged.
     */
    public static function previous(string $class): string
    {
        return self::all()[$class] ?? $class;
    }

    /**
     * Resolve 2.x names, and declare each one as soon as its class is loaded.
     *
     * The second part matters: PHP does not autoload for a type hint,
     * instanceof or catch, so a name that was only resolved on first use
     * would make f(\App\Models\Order\Order $order) reject an order.
     */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        spl_autoload_register(static function (string $class): void {
            $previous = self::all()[$class] ?? null;

            if ($previous !== null) {
                foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                    if ($loader->loadClass($class)) {
                        break;
                    }
                }

                if (self::isLoaded($class) && ! self::isLoaded($previous)) {
                    class_alias($class, $previous);
                }

                return;
            }

            $current = self::current($class);

            if ($current === $class) {
                return;
            }

            if (! self::isLoaded($current)) {
                // Loads it through the branch above, which declares $class.
                spl_autoload_call($current);
            }

            // The class can already be loaded without its 2.x name, if
            // another autoloader loaded it before this one was registered.
            // Declare the name here, so no later autoloader goes looking for
            // a 2.x file.
            if (self::isLoaded($current) && ! self::isLoaded($class)) {
                class_alias($current, $class);
            }
        }, prepend: true);
    }

    private static function isLoaded(string $class): bool
    {
        return class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false);
    }
}
