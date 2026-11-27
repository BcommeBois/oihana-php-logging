<?php

namespace oihana\logging;

use Monolog\ErrorHandler;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;

use Psr\Log\LoggerInterface;

use oihana\logging\enums\MonoLogParam;

/**
 * MonoLogManager is a PSR-3 compatible logger manager using Monolog.
 *
 * This class provides:
 * - Creation of a Monolog logger with a rotating file handler.
 * - Customizable log formats and date formats.
 * - Options for inline line breaks, ignoring empty context/extra, and stack traces.
 * - Management of file and directory permissions for log storage.
 * When a log directory does not exist, it is automatically created using the configured `dirPermissions`
 * and a temporary `umask` of 0002 to ensure group writable directories (e.g., 0664 / 2775)
 * for collaborative environments.
 * - Automatic error and exception handling registration via Monolog's ErrorHandler, which a dedicated
 *   log turns off with `registerErrorHandler` : PHP errors then stay in the main log of the application.
 *
 * Example usage:
 * ```php
 * $loggerManager = new MonoLogManager
 * ([
 *     'directory' => '/var/log/myapp',
 *     'filePermissions' => 0o664, // or the octal string '0664'
 *     'allowInlineLineBreaks' => true,
 *     'level' => Level::Info,
 *     'maxFiles' => 7
 * ]);
 *
 * $logger = $loggerManager->createLogger();
 * $logger->info('Application started');
 * ```
 *
 * @package oihana\logging
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.0.0
 */
class MonoLogManager extends LoggerManager
{
    /**
     * Creates a new MonoLogManager instance.
     *
     * @param array{
     *     allowInlineLineBreaks?       : bool|null   , // Whether to allow inline line breaks in log entries.
     *     bubbles?                     : bool|null   , // Indicates if the bubbling is active.
     *     directory?                   : string|null , // Base log directory.
     *     dirPermissions?              : int|string|null , // Directory permissions : an octal integer (0o2775) or an octal string ("02775").
     *     filePermissions?             : int|string|null , // File permissions : an octal integer (0o664) or an octal string ("0664").
     *     extension?                   : string|null , // Log file extension (e.g., ".log").
     *     path?                        : string|null , // Subdirectory path inside $directory.
     *     dateFormat?                  : string|null , // Date format for log entries.
     *     format?                      : string|null , // Log message format string.
     *     includeStackTraces?          : bool|null   , // Whether to include exception stack traces.
     *     ignoreEmptyContextAndExtra?  : bool|null   , // Whether to ignore empty context and extra.
     *     level?                       : int|null    , // Default log level (Monolog\Level).
     *     maxFiles?                    : int|null    , // Maximum number of rotating log files.
     *     registerErrorHandler?        : bool|null     // Whether createLogger() registers the logger as the PHP error handler (default true).
     * } $init Optional initialization options.
     *
     * A permission given as a **string** is read as octal digits (`"0664"`) ; given as an
     * **integer**, it is taken as is (`0o664`, `0664`, `436`). Both name the same permissions.
     *
     * @param string|null $name Optional logger channel name.
     */
    public function __construct( array $init = [] , ?string $name = null )
    {
        parent::__construct( $init , $name ) ;

        $filePermissions = $init[ MonoLogParam::FILE_PERMISSIONS ] ?? $this->filePermissions ;
        $level           = $init[ MonoLogParam::LEVEL ] ?? $this->level ;

        $this->allowInlineLineBreaks      = boolval( $init[ MonoLogParam::ALLOW_INLINE_LINE_BREAKS  ] ?? $this->allowInlineLineBreaks ) ;
        $this->bubbles                    = boolval( $init[ MonoLogParam::BUBBLES  ] ?? $this->bubbles ) ;
        $this->dateFormat                 = $init[ MonoLogParam::DATE_FORMAT ] ?? $this->dateFormat ;
        $this->filePermissions            = is_string( $filePermissions ) ? octdec( $filePermissions ) : (int) $filePermissions ;
        $this->format                     = $init[ MonoLogParam::FORMAT ] ?? $this->format ;
        $this->includeStackTraces         = $init[ MonoLogParam::INCLUDE_STACK_TRACES ] ?? $this->includeStackTraces ;
        $this->ignoreEmptyContextAndExtra = $init[ MonoLogParam::IGNORE_EMPTY_CONTEXT_AND_EXTRA ] ?? $this->ignoreEmptyContextAndExtra ;
        $this->level                      = $level instanceof Level ? $level : intval( $level ) ;
        $this->maxFiles                   = intval( $init[ MonoLogParam::MAX_FILES ] ?? $this->maxFiles ) ;
        $this->registerErrorHandler       = boolval( $init[ MonoLogParam::REGISTER_ERROR_HANDLER ] ?? $this->registerErrorHandler ) ;
    }

    /**
     * Whether to allow inline line breaks in log entries.
     * @var bool
     */
    public bool $allowInlineLineBreaks = true ;

    /**
     * Indicates if the logger should bubble messages to higher-level loggers.
     * @var bool
     */
    public bool $bubbles = true ;

    /**
     * The date format to use in log entries.
     * Defaults to "Y-m-d H:i:s".
     * @var string
     */
    public string $dateFormat = 'Y-m-d H:i:s' ;

    /**
     * File permissions for new log files.
     * Defaults to 0664.
     * @var int|float
     */
    public int|float $filePermissions = 0664 ;

    /**
     * Format string for log messages.
     * @var string
     */
    public string $format = "%datetime% %channel% %level_name% %message% %context% %extra%\n" ;

    /**
     * Whether to include exception stack traces in log messages.
     * @var bool
     */
    public bool $includeStackTraces = false ;

    /**
     * Whether to ignore empty context and extra arrays in log messages.
     * @var bool
     */
    public bool $ignoreEmptyContextAndExtra = true ;

    /**
     * The default log level for the logger (Monolog\Level or int).
     * @var int|Level
     */
    public int|Level $level = Level::Debug ;

    /**
     * Maximum number of log files to keep in rotation.
     * @var int
     */
    public int $maxFiles = 0 ;

    /**
     * Whether {@see createLogger()} registers the logger with Monolog's ErrorHandler.
     *
     * When true (the default), the logger receives the PHP errors, the uncaught exceptions and the fatal
     * errors. A dedicated log, created next to the main log of an application, sets it to false : it then
     * receives only what is written to it, and the PHP errors stay in the main log.
     *
     * @var bool
     */
    public bool $registerErrorHandler = true ;

    /**
     * Creates and configures a logger instance.
     *
     * This method sets up a logger with a rotating file handler and a custom formatter. When
     * {@see $registerErrorHandler} is true (the default), it also registers the logger with Monolog's
     * ErrorHandler, to capture the PHP errors, the uncaught exceptions and the fatal errors.
     *
     * @return LoggerInterface The configured logger instance.
     */
    public function createLogger():LoggerInterface
    {
        // $this->ensureDirectory();

        $logger = new Logger( $this->getFileName() );

        $handler = new RotatingFileHandler
        (
            $this->getFilePath() ,
            $this->maxFiles ,
            $this->level ,
            $this->bubbles ,
            $this->filePermissions
        ) ;

        $handler->setFormatter( $this->getFormatter() );

        $logger->pushHandler( $handler );

        if( $this->registerErrorHandler )
        {
            ErrorHandler::register( $logger ) ;
        }

        return $logger ;
    }

    /**
     * Retrieves the formatter instance.
     * @return FormatterInterface
     */
    public function getFormatter():FormatterInterface
    {
        if ( $this->formatter === null )
        {
            $this->formatter = new LineFormatter
            (
                $this->format ,
                $this->dateFormat ,
                $this->allowInlineLineBreaks ,
                $this->ignoreEmptyContextAndExtra ,
                $this->includeStackTraces
            );
        }
        return $this->formatter ;
    }

    /**
     * Internal line formatter instance for Monolog.
     * @var ?FormatterInterface
     */
    protected ?FormatterInterface $formatter = null ;
}