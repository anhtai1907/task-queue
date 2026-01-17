<?php

/**
 * ScriptExecutor - Multi-language script execution for the Task Queue system.
 *
 * Provides a unified interface for executing scripts in different languages
 * (Python, PHP, R) with consistent timeout handling, output capture, and
 * result parsing.
 *
 * ## Supported Languages
 *
 * | Type   | Command   | Extension | Output File      |
 * |--------|-----------|-----------|------------------|
 * | python | python    | .py       | run.Pyout        |
 * | php    | php       | .php      | run.Phpout       |
 * | r      | Rscript   | .r        | run.Rout         |
 *
 * ## Expected Output Format
 *
 * Scripts should write their result to `result.json` in the working directory.
 * The executor reads and parses this file after execution.
 *
 * @package TaskQueue\Helpers
 */
class ScriptExecutor
{
    const TYPE_PYTHON = 'python';
    const TYPE_PHP = 'php';
    const TYPE_R = 'r';

    /** Special value indicating no timeout limit */
    const NO_TIMEOUT = -1;

    /** Default timeout in seconds (5 minutes) */
    const DEFAULT_TIMEOUT = 300;

    /**
     * Executes a script with the specified language.
     *
     * @param string $script   The script content to execute
     * @param string $workDir  Working directory for execution
     * @param string $type     Script type (use TYPE_* constants)
     * @param int    $timeout  Timeout in seconds, or NO_TIMEOUT for unlimited
     * @return array|null Decoded JSON result or null if no result
     * @throws Exception If execution fails or times out
     */
    public static function execute($script, $workDir, $type, $timeout = self::DEFAULT_TIMEOUT)
    {
        self::validateParameters($type, $timeout);

        $config = self::getLanguageConfig($type);
        $scriptPath = "{$workDir}/run.{$config['extension']}";

        if (!file_put_contents($scriptPath, $script)) {
            throw new Exception("Failed to write script file: {$scriptPath}");
        }

        $command = self::buildCommand($workDir, $config, $timeout);
        $output = shell_exec($command);

        if ($output === null) {
            throw new Exception("Shell execution failed - check system resources and permissions");
        }

        $exitCode = self::extractExitCode($output);
        self::handleExitCode($exitCode, $timeout);

        return self::parseResult($workDir, $output);
    }

    /**
     * Executes a Python script.
     *
     * @param string $script  Script content
     * @param string $workDir Working directory
     * @param int    $timeout Timeout in seconds
     * @return array|null Result data
     */
    public static function executePython($script, $workDir, $timeout = self::DEFAULT_TIMEOUT)
    {
        return self::execute($script, $workDir, self::TYPE_PYTHON, $timeout);
    }

    /**
     * Executes a PHP script.
     *
     * @param string $script  Script content
     * @param string $workDir Working directory
     * @param int    $timeout Timeout in seconds
     * @return array|null Result data
     */
    public static function executePhp($script, $workDir, $timeout = self::DEFAULT_TIMEOUT)
    {
        return self::execute($script, $workDir, self::TYPE_PHP, $timeout);
    }

    /**
     * Executes an R script.
     *
     * R uses a different execution pattern (R CMD BATCH) which produces
     * output in run.Rout file.
     *
     * @param string $script  Script content
     * @param string $workDir Working directory
     * @param int    $timeout Timeout in seconds
     * @return array|null Result data
     */
    public static function executeR($script, $workDir, $timeout = self::DEFAULT_TIMEOUT)
    {
        $scriptPath = "{$workDir}/run.R";

        if (!file_put_contents($scriptPath, $script)) {
            throw new Exception("Failed to write R script file: {$scriptPath}");
        }

        $timeoutPrefix = self::getTimeoutPrefix($timeout);
        $command = "cd {$workDir} && " .
                   "{$timeoutPrefix}R CMD BATCH -q --no-save --no-restore --no-timing run.R; " .
                   "echo \"EXIT_CODE:\$?\"";

        $output = shell_exec($command);

        if ($output === null) {
            throw new Exception("R execution failed - check system resources and permissions");
        }

        $exitCode = self::extractExitCode($output);
        self::handleExitCode($exitCode, $timeout);

        return self::parseResult($workDir, $output);
    }

    /**
     * Checks if a script type is supported.
     *
     * @param string $type Script type to check
     * @return bool True if supported
     */
    public static function isSupported($type)
    {
        return in_array(strtolower($type), [
            self::TYPE_PYTHON,
            self::TYPE_PHP,
            self::TYPE_R,
        ]);
    }

    /**
     * Validates execution parameters.
     *
     * @param string $type    Script type
     * @param int    $timeout Timeout value
     * @throws Exception If parameters are invalid
     */
    private static function validateParameters($type, $timeout)
    {
        if (!self::isSupported($type)) {
            throw new Exception("Unsupported script type: {$type}");
        }

        if (!is_numeric($timeout) || ($timeout != self::NO_TIMEOUT && $timeout <= 0)) {
            throw new Exception("Invalid timeout value: {$timeout}");
        }
    }

    /**
     * Gets language-specific configuration.
     *
     * @param string $type Script type
     * @return array Configuration with extension, command, redirect
     */
    private static function getLanguageConfig($type)
    {
        $configs = [
            self::TYPE_PYTHON => [
                'extension' => 'py',
                'command'   => 'python',
                'redirect'  => '> run.Pyout 2>&1',
            ],
            self::TYPE_PHP => [
                'extension' => 'php',
                'command'   => 'php',
                'redirect'  => '> run.Phpout 2>&1',
            ],
            self::TYPE_R => [
                'extension' => 'r',
                'command'   => 'Rscript',
                'redirect'  => '',
            ],
        ];

        return $configs[strtolower($type)];
    }

    /**
     * Builds the shell command for execution.
     *
     * @param string $workDir Working directory
     * @param array  $config  Language configuration
     * @param int    $timeout Timeout value
     * @return string Complete shell command
     */
    private static function buildCommand($workDir, $config, $timeout)
    {
        $timeoutPrefix = self::getTimeoutPrefix($timeout);
        $scriptFile = "run.{$config['extension']}";

        return "cd {$workDir} && " .
               "{$timeoutPrefix}{$config['command']} {$scriptFile} {$config['redirect']}; " .
               "echo \"EXIT_CODE:\$?\"";
    }

    /**
     * Gets the timeout command prefix.
     *
     * @param int $timeout Timeout value
     * @return string Timeout prefix or empty string
     */
    private static function getTimeoutPrefix($timeout)
    {
        if ($timeout == self::NO_TIMEOUT) {
            return '';
        }

        return "timeout {$timeout} ";
    }

    /**
     * Extracts exit code from command output.
     *
     * @param string $output Shell output
     * @return string|null Exit code or null if not found
     * @throws Exception If exit code cannot be determined
     */
    private static function extractExitCode($output)
    {
        if (preg_match('/EXIT_CODE:(\d+)$/', $output, $matches)) {
            return $matches[1];
        }

        throw new Exception("Failed to determine script exit status");
    }

    /**
     * Handles exit code, throwing exceptions for timeout.
     *
     * @param string $exitCode Exit code from command
     * @param int    $timeout  Configured timeout
     * @throws Exception If script timed out
     */
    private static function handleExitCode($exitCode, $timeout)
    {
        // Exit code 124 indicates timeout from the `timeout` command
        if ($timeout != self::NO_TIMEOUT && $exitCode === '124') {
            throw new Exception("Script execution timed out after {$timeout} seconds");
        }
    }

    /**
     * Parses the result JSON file.
     *
     * @param string $workDir Working directory
     * @param string $output  Shell output for logging
     * @return array|null Parsed result
     * @throws Exception If result file is missing or invalid
     */
    private static function parseResult($workDir, $output)
    {
        $resultFile = "{$workDir}/result.json";
        $logFile = "{$workDir}/process.log";

        if (!file_exists($resultFile)) {
            self::appendToLog($logFile, "Result file not found\n" . $output);
            throw new Exception("Result file not found: {$resultFile}");
        }

        $content = file_get_contents($resultFile);
        if ($content === false) {
            self::appendToLog($logFile, "Failed to read result file\n" . $output);
            throw new Exception("Failed to read result file: {$resultFile}");
        }

        $result = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            self::appendToLog($logFile, "Invalid JSON: " . json_last_error_msg() . "\n" . $output);
            throw new Exception("Invalid JSON result: " . json_last_error_msg());
        }

        return $result;
    }

    /**
     * Appends a message to the log file.
     *
     * @param string $logFile Log file path
     * @param string $message Message to append
     */
    private static function appendToLog($logFile, $message)
    {
        file_put_contents($logFile, $message, FILE_APPEND);
    }
}
