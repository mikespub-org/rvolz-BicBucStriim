<?php

namespace BicBucStriim\Framework;

use Twig\Environment;

/**
 * An implementation of RendererInterface that uses Twig.
 */
class TwigRenderer implements RendererInterface
{
    private readonly Environment $twig;

    public function __construct(Environment $twig)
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
