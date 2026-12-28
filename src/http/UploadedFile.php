<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\http;

use Psr\Http\Message\UploadedFileInterface;
use yii\base\{InvalidConfigException, Model};
use yii\helpers\Html;
use yii2\extensions\psrbridge\adapter\ServerRequestAdapter;
use yii2\extensions\psrbridge\creator\FullPathUploadedFile;
use yii2\extensions\psrbridge\exception\Message;

use function fclose;
use function is_array;
use function is_resource;
use function is_string;
use function str_ends_with;
use function str_starts_with;
use function substr;

/**
 * Reads Yii uploaded files from the PSR-7 request attached to the bridge {@see Request}.
 *
 * The lookup methods throw `InvalidConfigException` until a request is attached; `$_FILES` is never read.
 * `fullPath` is filled when the PSR-7 uploaded file is a {@see FullPathUploadedFile}, as the bridge request creator
 * builds from `$_FILES`; other PSR-7 uploaded files have no such value and leave it `null`.
 * Successful upload conversion detaches the PSR stream resource for Yii file handling. Failed uploads preserve
 * their error without accessing the stream. {@see reset()} closes retained resources and clears both bridge and
 * parent Yii caches; the bridge application invokes it before attaching each request.
 */
class UploadedFile extends \yii\web\UploadedFile
{
    /**
     * Uploaded files cache.
     *
     * @var array<
     *   string,
     *   array{
     *     name: string,
     *     tempName: string,
     *     tempResource: resource|null,
     *     type: string,
     *     size: int,
     *     error: int,
     *     fullPath: string|null
     *   }
     * >
     */
    public static $_files = [];

    /**
     * PSR-7 ServerRequestAdapter for bridging PSR-7 UploadedFileInterface.
     */
    private static ServerRequestAdapter|null $psr7Adapter = null;

    /**
     * Returns the instance of the uploaded file associated with the specified model attribute.
     *
     * Retrieves the uploaded file instance for the given model and attribute, supporting array-indexed attribute names
     * such as '[1]file' for tabular uploads or 'file[1]' for file arrays. The method resolves the input name using
     * {@see Html::getInputName()} and delegates to {@see getInstanceByName()} for file lookup.
     *
     * @param Model $model Data model.
     * @param string $attribute Attribute name, which may contain array indexes (for example, '[1]file', 'file[1]').
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return static|null Instance of the uploaded file, or `null` if no file was uploaded for the attribute.
     */
    public static function getInstance($model, $attribute): self|null
    {
        $name = Html::getInputName($model, $attribute);

        return static::getInstanceByName($name);
    }

    /**
     * Returns the instance of the uploaded file for the specified input name.
     *
     * @param string $name Name of the file input field.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return static|null Instance of the uploaded file, or `null` if no file was uploaded for the name.
     */
    public static function getInstanceByName($name): self|null
    {
        $files = self::loadFiles();

        // @phpstan-ignore new.static (Yii factories preserve late static binding.)
        return isset($files[$name]) ? new static($files[$name]) : null;
    }

    /**
     * Returns an array of uploaded file instances associated with the specified model attribute.
     *
     * Resolves the input name for the given model and attribute using {@see Html::getInputName()} and delegates to
     * {@see getInstancesByName()} for file lookup. Supports array-indexed attribute names for tabular file uploading,
     * such as '[1]file'.
     *
     * @param Model $model Data model.
     * @param string $attribute Attribute name, which may contain array indexes (for example, '[1]file').
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return list<static> Uploaded files for the attribute.
     */
    public static function getInstances($model, $attribute): array
    {
        $name = Html::getInputName($model, $attribute);

        return static::getInstancesByName($name);
    }

    /**
     * Returns an array of uploaded file instances for the specified input name.
     *
     * Iterates over the internal file cache and collects all uploaded files whose keys match the given input name or
     * are prefixed with the input name followed by an opening bracket (for array-style file inputs).
     *
     * @param string $name Name of the file input field or array of files.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return list<static> Uploaded files for the input name.
     */
    public static function getInstancesByName($name): array
    {
        $files = self::loadFiles();

        if (str_ends_with($name, '[]')) {
            $name = substr($name, 0, -2);
        }

        if (isset($files[$name])) {
            // @phpstan-ignore new.static (Yii factories preserve late static binding.)
            return [new static($files[$name])];
        }

        $results = [];

        foreach ($files as $key => $file) {
            if (str_starts_with($key, "{$name}[")) {
                // @phpstan-ignore new.static (Yii factories preserve late static binding.)
                $results[] = new static($file);
            }
        }

        return $results;
    }

    /**
     * Resets the internal uploaded files cache, PSR-7 adapter state, and closes any open tempResource handles.
     */
    public static function reset(): void
    {
        self::closeResources();

        self::$_files = [];
        self::$psr7Adapter = null;

        parent::reset();
    }

    /**
     * Sets the PSR-7 ServerRequestAdapter for file handling.
     *
     * @param ServerRequestAdapter $adapter PSR-7 adapter containing UploadedFileInterface instances.
     */
    public static function setPsr7Adapter(ServerRequestAdapter $adapter): void
    {
        self::$psr7Adapter = $adapter;
    }

    /**
     * Closes any open tempResource handles stored in the internal cache.
     */
    private static function closeResources(): void
    {
        foreach (self::$_files as $entry) {
            if (is_resource($entry['tempResource'])) {
                @fclose($entry['tempResource']);
            }
        }
    }

    /**
     * Converts a PSR-7 UploadedFileInterface to Yii UploadedFile format.
     *
     * Maps PSR-7 file properties to the array structure expected by Yii UploadedFile constructor, ensuring proper
     * handling of file metadata, error codes, and stream resources.
     *
     * Handles edge cases such as missing metadata, stream resource extraction, and proper error code mapping to
     * maintain full compatibility with Yii file validation and processing workflows.
     *
     * @param UploadedFileInterface $psr7File PSR-7 UploadedFileInterface to convert.
     *
     * @return array{
     *   name: string,
     *   tempName: string,
     *   tempResource: resource|null,
     *   type: string,
     *   size: int,
     *   error: int,
     *   fullPath: string|null
     * }
     */
    private static function convertPsr7FileToLegacyFormat(UploadedFileInterface $psr7File): array
    {
        $error = $psr7File->getError();
        $fullPath = $psr7File instanceof FullPathUploadedFile ? $psr7File->getFullPath() : null;

        if ($error !== UPLOAD_ERR_OK) {
            return [
                'name' => $psr7File->getClientFilename() ?? '',
                'tempName' => '',
                'tempResource' => null,
                'type' => $psr7File->getClientMediaType() ?? '',
                'size' => (int) $psr7File->getSize(),
                'error' => $error,
                'fullPath' => $fullPath,
            ];
        }

        $stream = $psr7File->getStream();
        $uri = $stream->getMetadata('uri');

        return [
            'name' => $psr7File->getClientFilename() ?? '',
            'tempName' => is_string($uri) ? $uri : '',
            'tempResource' => $stream->detach(),
            'type' => $psr7File->getClientMediaType() ?? '',
            'size' => (int) $psr7File->getSize(),
            'error' => $error,
            'fullPath' => $fullPath,
        ];
    }

    /**
     * Loads the uploaded files of the attached PSR-7 request into the cache on first use and returns the cache.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array<
     *   string,
     *   array{
     *     name: string,
     *     tempName: string,
     *     tempResource: resource|null,
     *     type: string,
     *     size: int,
     *     error: int,
     *     fullPath: string|null,
     *   }
     * >
     */
    private static function loadFiles(): array
    {
        $adapter = self::$psr7Adapter
            ?? throw new InvalidConfigException(Message::PSR7_REQUEST_ADAPTER_NOT_SET->getMessage());

        if (self::$_files === []) {
            /**
             * @var array<string, mixed[]|UploadedFileInterface> $uploadedFiles
             */
            $uploadedFiles = $adapter->getUploadedFiles();

            foreach ($uploadedFiles as $name => $file) {
                self::processPsr7File($name, $file);
            }
        }

        return self::$_files;
    }

    /**
     * Processes a PSR-7 UploadedFileInterface and converts it to Yii format.
     *
     * Handles both single files and arrays of files, recursively processing nested structures to maintain compatibility
     * with complex form-based file uploads using array notation.
     *
     * Converts PSR-7 UploadedFileInterface properties to the format expected by Yii UploadedFile, including proper
     * error code mapping and stream resource handling.
     *
     * @param string $name Field name for the uploaded file(s).
     * @param mixed[]|UploadedFileInterface $file PSR-7 UploadedFileInterface or array of files.
     */
    private static function processPsr7File(string $name, UploadedFileInterface|array $file): void
    {
        if ($file instanceof UploadedFileInterface) {
            self::$_files[$name] = self::convertPsr7FileToLegacyFormat($file);
        } elseif (is_array($file)) {
            foreach ($file as $key => $nestedFile) {
                $nestedName = $name . '[' . $key . ']';

                if ($nestedFile instanceof UploadedFileInterface || is_array($nestedFile)) {
                    self::processPsr7File($nestedName, $nestedFile);
                }
            }
        }
    }
}
