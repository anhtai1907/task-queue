<?php

/**
 * FileUtils - File operation utilities for the Task Queue system.
 *
 * Provides safe file operations with proper error handling.
 * These utilities are used across multiple components for
 * consistent file access patterns.
 *
 * @package TaskQueue\Helpers
 */
class FileUtils
{
    /**
     * Safely reads and decodes a JSON file.
     *
     * Returns null if the file does not exist, is not readable,
     * or contains invalid JSON. This enables graceful fallback
     * in the three-tier recovery strategy.
     *
     * @param string $filePath Absolute path to JSON file
     * @return array|null Decoded data or null on failure
     */
    public static function readJson($filePath)
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return null;
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            return null;
        }

        $data = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }

        return $data;
    }

    /**
     * Writes data to a JSON file with pretty printing.
     *
     * @param string $filePath Absolute path to JSON file
     * @param mixed  $data     Data to encode and write
     * @return bool True if write succeeded
     */
    public static function writeJson($filePath, $data)
    {
        $directory = dirname($filePath);
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $content = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($content === false) {
            return false;
        }

        return file_put_contents($filePath, $content) !== false;
    }

    /**
     * Ensures a directory exists, creating it if necessary.
     *
     * @param string $path Directory path
     * @param int    $mode Permission mode (default 0755)
     * @return bool True if directory exists or was created
     */
    public static function ensureDirectory($path, $mode = 0755)
    {
        if (is_dir($path)) {
            return true;
        }

        return mkdir($path, $mode, true);
    }

    /**
     * Safely deletes a file if it exists.
     *
     * @param string $filePath File path to delete
     * @return bool True if deleted or didn't exist
     */
    public static function safeDelete($filePath)
    {
        if (!file_exists($filePath)) {
            return true;
        }

        return unlink($filePath);
    }

    /**
     * Copies a file only if the source exists and destination doesn't.
     *
     * @param string $source      Source file path
     * @param string $destination Destination file path
     * @return bool True if copied or skipped (destination exists)
     */
    public static function safeCopy($source, $destination)
    {
        if (!file_exists($source)) {
            return false;
        }

        if (file_exists($destination)) {
            return true;
        }

        return copy($source, $destination);
    }

    /**
     * Moves a file from source to destination.
     *
     * @param string $source      Source file path
     * @param string $destination Destination file path
     * @return bool True if moved successfully
     */
    public static function moveFile($source, $destination)
    {
        if (!file_exists($source)) {
            return false;
        }

        $destDir = dirname($destination);
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        return rename($source, $destination);
    }
}
