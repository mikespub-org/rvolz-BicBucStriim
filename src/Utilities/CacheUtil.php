<?php

/**
 * BicBucStriim
 *
 * Copyright 2012-2023 Rainer Volz
 * Copyright 2023-     mikespub
 * Licensed under MIT License, see LICENSE
 *
 */

namespace BicBucStriim\Utilities;

use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/**
 * Utility class for cache adapter statistics and entries
 */
class CacheUtil
{
    /**
     * Get cache stats and entries based on adapter type
     *
     * @param object $cachePool
     * @param string $sort Sort key (key, size, hits, mtime, ttl)
     * @param string $direction Sort direction (asc, desc)
     * @return array<string, mixed>
     */
    public static function getCacheInfo($cachePool, $sort = 'key', $direction = 'asc'): array
    {
        $adapterClass = $cachePool::class;

        if ($cachePool instanceof ApcuAdapter) {
            return self::getApcuInfo($sort, $direction);
        }
        if ($cachePool instanceof FilesystemAdapter) {
            return self::getFilesystemInfo($cachePool, $sort, $direction);
        }
        return [
            'adapter' => $adapterClass,
            'stats_available' => false,
            'entries' => [],
        ];
    }

    /**
     * Get cache stats and entries for APCu adapter
     * @param string $sort
     * @param string $direction
     * @return array<string, mixed>
     */
    protected static function getApcuInfo($sort = 'key', $direction = 'asc'): array
    {
        if (!function_exists('apcu_cache_info')) {
            return [
                'adapter' => 'APCu',
                'stats_available' => false,
                'entries' => [],
            ];
        }

        $info = apcu_cache_info();
        $namespace = 'BicBucStriim:';
        $filtered = array_filter($info['cache_list'] ?? [], function ($entry) use ($namespace) {
            return str_starts_with($entry['info'] ?? '', $namespace);
        });

        $entries = [];
        foreach ($filtered as $entry) {
            $key = substr($entry['info'] ?? '', strlen($namespace));
            $ttl = (int) ($entry['ttl'] ?? 0);
            $size = (int) ($entry['mem_size'] ?? 0);
            $mtime = (int) ($entry['mtime'] ?? 0);
            $entries[] = [
                'key' => $key,
                'hits' => (int) ($entry['num_hits'] ?? 0),
                'size' => $size,
                'mtime' => $mtime,
                'ttl' => $ttl,
                'expiry' => $ttl > 0 ? $mtime + $ttl : 0,
            ];
        }

        usort($entries, self::getSortFunction($sort));

        // Apply direction
        if ($direction === 'desc') {
            $entries = array_reverse($entries);
        }

        return [
            'adapter' => 'APCu',
            'num_entries' => count($entries),
            'mem_size' => (int) ($info['mem_size'] ?? 0),
            'mem_avail' => (int) ($info['mem_avail'] ?? 0),
            'stats_available' => true,
            'entries' => $entries,
        ];
    }

    /**
     * Get cache stats and entries for Filesystem adapter
     * @see \Symfony\Component\Cache\Traits\FilesystemCommonTrait::scanHashDir()
     * @param FilesystemAdapter $cachePool
     * @param string $sort
     * @param string $direction
     * @return array<string, mixed>
     */
    protected static function getFilesystemInfo($cachePool, $sort = 'key', $direction = 'asc'): array
    {
        $ref = new \ReflectionClass($cachePool);
        $prop = $ref->getProperty('directory');
        $directory = $prop->getValue($cachePool);

        $entries = [];
        $count = 0;
        $totalSize = 0;

        if (is_dir($directory)) {
            $chars = '+-ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
            for ($i = 0; $i < 38; ++$i) {
                $dir1 = $directory . $chars[$i];
                if (!is_dir($dir1)) {
                    continue;
                }
                for ($j = 0; $j < 38; ++$j) {
                    $dir2 = $dir1 . \DIRECTORY_SEPARATOR . $chars[$j];
                    if (!is_dir($dir2)) {
                        continue;
                    }
                    foreach (@scandir($dir2, \SCANDIR_SORT_NONE) ?: [] as $file) {
                        if ($file === '.' || $file === '..') {
                            continue;
                        }
                        $filePath = $dir2 . \DIRECTORY_SEPARATOR . $file;
                        if (!is_file($filePath)) {
                            continue;
                        }
                        $count++;
                        $totalSize += filesize($filePath);

                        // @see \Symfony\Component\Cache\Traits\FilesystemTrait::doSave()
                        $content = @file_get_contents($filePath);
                        if ($content === false) {
                            continue;
                        }

                        $parts = explode("\n", $content, 3);
                        $expiry = (int) ($parts[0] ?? 0);
                        $key = rawurldecode(rtrim($parts[1] ?? ''));

                        $entries[] = [
                            'key' => $key,
                            'size' => filesize($filePath),
                            'mtime' => filemtime($filePath),
                            'expiry' => $expiry,
                            'ttl' => max(0, $expiry - time()),
                        ];
                    }
                }
            }
        }

        usort($entries, self::getSortFunction($sort) ?? self::getSortFunction('key'));

        // Apply direction
        if ($direction === 'desc') {
            $entries = array_reverse($entries);
        }

        return [
            'adapter' => 'Filesystem',
            'directory' => $directory,
            'num_entries' => $count,
            'total_size' => $totalSize,
            'stats_available' => true,
            'entries' => $entries,
        ];
    }

    /**
     * Summary of getSortFunction
     * @param string $sort
     * @return (callable(array, array): int)
     */
    protected static function getSortFunction($sort)
    {
        return match ($sort) {
            'size', 'hits', 'mtime', 'ttl' => static function (array $a, array $b) use ($sort) {
                $valA = (int) ($a[$sort] ?? 0);
                $valB = (int) ($b[$sort] ?? 0);
                return $valA <=> $valB;
            },
            // 'key'
            default => static function (array $a, array $b) {
                return strcmp($a['key'] ?? '', $b['key'] ?? '');
            },
        };
    }

    /**
     * Get Twig cache summary stats
     * @param bool|string|\Twig\Cache\CacheInterface $cache
     * @param bool $clear Whether to delete compiled template files
     * @return array{enabled: bool, available: bool, directory?: string, num_entries?: int, total_size?: int, cleared?: int}
     */
    public static function getTwigCacheStats($cache, $clear = false): array
    {
        if ($cache === false) {
            return [
                'enabled' => false,
                'available' => false,
            ];
        }

        if (is_string($cache)) {
            $directory = rtrim($cache, '/');
            if (!is_dir($directory)) {
                return [
                    'enabled' => true,
                    'available' => false,
                    'directory' => $directory,
                ];
            }

            if ($clear) {
                $deleted = self::clearTwigCache($directory);
                return [
                    'enabled' => true,
                    'available' => true,
                    'directory' => $directory,
                    'num_entries' => 0,
                    'total_size' => 0,
                    'cleared' => $deleted,
                ];
            }

            $numEntries = 0;
            $totalSize = 0;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $numEntries++;
                    $totalSize += $file->getSize();
                }
            }

            return [
                'enabled' => true,
                'available' => true,
                'directory' => $directory,
                'num_entries' => $numEntries,
                'total_size' => $totalSize,
            ];
        }

        // Custom \Twig\Cache\CacheInterface implementation - cannot introspect
        return [
            'enabled' => true,
            'available' => false,
        ];
    }

    /**
     * Clear Twig cache directory
     * @param string $directory
     * @return int
     */
    public static function clearTwigCache($directory)
    {
        $deleted = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                if (@unlink($file->getPathname())) {
                    $deleted++;
                }
            } elseif ($file->isDir()) {
                @rmdir($file->getPathname());
            }
        }
        return $deleted;
    }
}
