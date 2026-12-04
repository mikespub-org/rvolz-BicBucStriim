<?php

declare(strict_types=1);

namespace BicBucStriim\Framework;

use Twig\Environment as TwigEnvironment;

/**
 * An implementation of RendererInterface that uses Twig within a Symfony application.
 *
 * Takes the Twig environment via constructor injection (same as TwigRenderer
 * and LaravelRenderer) so it works with plain Twig setup and is testable
 * without booting symfony/framework-bundle.
 */
class SymfonyRenderer implements RendererInterface
{
    private readonly TwigEnvironment $twig;

    public function __construct(TwigEnvironment $twig)
    {
        $this->twig = $twig;
    }

    /**
     * {@inheritdoc}
     */
    public function render(string $template, array $data = []): string
    {
        return $this->twig->render($template, $data);
    }

    /**
     * {@inheritdoc}
     */
    public function prependPath(string $path): void
    {
        $loader = $this->twig->getLoader();
        if ($loader instanceof \Twig\Loader\FilesystemLoader) {
            $loader->prependPath($path);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function addFilter(string $name, callable $callback): void
    {
        $filter = new \Twig\TwigFilter($name, $callback);
        $this->twig->addFilter($filter);
    }

    /**
     * {@inheritdoc}
     */
    public function addFunction(string $name, callable $callback): void
    {
        $function = new \Twig\TwigFunction($name, $callback);
        $this->twig->addFunction($function);
    }

    /**
     * {@inheritdoc}
     */
    public function getCache(): bool|string|\Twig\Cache\CacheInterface
    {
        return $this->twig->getCache();
    }
}
