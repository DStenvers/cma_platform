<?php
declare(strict_types=1);

namespace App\Library;

/**
 * LibUpload - File upload handler (replacement for ASP libUpload class)
 *
 * Handles file uploads using PHP's native $_FILES functionality.
 * Provides compatibility layer for converted ASP code.
 */
class LibUpload
{
    /** @var bool Whether to generate random filename */
    public $Random = false;

    /** Why the last Save() refused the file, when the size rule did. */
    public $LastError = '';

    /** @var string Upload path relative to document root */
    public $Path = '';

    /** @var string Form field name containing the file */
    public $Fieldname = 'file';

    /** @var string Original or processed filename */
    public $Filename = '';

    /** @var string Full local filesystem path */
    public $FullLocalPath = '';

    /** @var array Form field values (for ASP objUpload("fieldname") compatibility) */
    private $formFields = [];

    /**
     * Constructor
     */
    public function __construct()
    {
        // Populate form fields from POST data
        foreach ($_POST as $key => $value) {
            $this->formFields[$key] = (object)['value' => $value];
        }
    }

    /**
     * Magic method to access form fields like objUpload("fieldname")
     * In converted code: $objUpload->objUpload("hid_path")->value
     *
     * @param string $name Field name
     * @return object|null Field object with value property
     */
    public function objUpload($name)
    {
        if (isset($this->formFields[$name])) {
            return $this->formFields[$name];
        }
        // Return empty object if field not found
        return (object)['value' => ''];
    }

    /**
     * Save the uploaded file
     *
     * @return bool True on success, false on failure
     */
    public function Save()
    {
        $fieldName = $this->Fieldname;

        // Check if file was uploaded
        if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
            return false;
        }

        $uploadedFile = $_FILES[$fieldName];

        // Size rule of the site (UPLOAD_MAX_MB, capped by php.ini). Marking the
        // upload as UPLOAD_ERR_FORM_SIZE lets every caller's existing error
        // mapping explain it.
        $tooLarge = Upload::sizeError($uploadedFile);
        if ($tooLarge !== null) {
            $this->LastError = $tooLarge;
            $_FILES[$fieldName]['error'] = UPLOAD_ERR_FORM_SIZE;
            return false;
        }

        // Get original filename
        $originalFilename = basename((string) $uploadedFile['name']);
        // dubbele punten (bv. "def..docx") geven een ongeldig pad bij openen
        $originalFilename = preg_replace('/\.{2,}/', '.', $originalFilename);

        // Determine final filename:
        //   - Random: always generate a unique name (overrides any pre-set Filename)
        //   - Pre-set Filename: caller wants to control the name — e.g. the
        //     "Vervang bestand" / replace mode in file_outputfile.php sets
        //     Filename to the target before calling Save(). Don't clobber it.
        //   - Otherwise: use the uploaded file's original name.
        if ($this->Random) {
            $extension = pathinfo((string) $originalFilename, PATHINFO_EXTENSION);
            $this->Filename = uniqid('upload_', true) . '.' . $extension;
        } elseif ($this->Filename === '') {
            $this->Filename = $originalFilename;
        }

        // A pre-set Filename is the caller's, but it never gets a path: "../" and "dir/" are cut off. The final name must pass the extension check.
        $this->Filename = basename(str_replace('\\', '/', (string) $this->Filename));
        $this->Filename = preg_replace('/\.{2,}/', '.', $this->Filename) ?? $this->Filename;
        $extensionError = Upload::extensionError($this->Filename);
        if ($extensionError !== null) {
            $this->LastError = $extensionError;
            return false;
        }

        // Calculate full local path
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $uploadPath = rtrim($this->Path, '/\\');

        // Ensure path starts with /
        if ($uploadPath && $uploadPath[0] !== '/') {
            $uploadPath = '/' . $uploadPath;
        }

        $this->FullLocalPath = $uploadPath . '/';
        $fullPath = $documentRoot . $uploadPath;

        // Create directory if it doesn't exist
        if (!is_dir($fullPath)) {
            mkdir($fullPath, 0755, true);
        }

        // Full file path
        $destinationPath = $fullPath . '/' . $this->Filename;

        // Move uploaded file
        if ($this->moveUploadedFile((string) $uploadedFile['tmp_name'], $destinationPath)) {
            return true;
        }

        return false;
    }

    /**
     * move_uploaded_file() only works for a file PHP itself received through an HTTP upload, so a test (CLI) cannot call it;
     * a subclass overrides this. Production code never does.
     */
    protected function moveUploadedFile(string $from, string $to): bool
    {
        return move_uploaded_file($from, $to);
    }

    /**
     * Get uploaded file info
     *
     * @return array File information
     */
    public function getFileInfo()
    {
        return [
            'filename' => $this->Filename,
            'path' => $this->Path,
            'fullPath' => $this->FullLocalPath . $this->Filename,
            'random' => $this->Random
        ];
    }

    /**
     * Magic method to handle VBScript property-as-method calls
     * In VBScript, you can call objUpload.Filename or objUpload.Filename()
     * This allows converted code like $objUpload->Filename() to work
     *
     * @param string $name Method name (which is actually a property name)
     * @param array $arguments Arguments passed (usually empty for property access)
     * @return mixed Property value
     */
    public function __call($name, $arguments)
    {
        // Check if this is actually a public property.
        // PHP method calls are case-insensitive but property_exists() is
        // case-sensitive, so we resolve case-insensitively here to match the
        // VBScript-converted call sites (e.g. $obj->filename() must reach the
        // Filename property). Without this, lowercase calls throw a
        // BadMethodCallException AFTER the file is already written, leaving
        // the file on disk but the user thinking the upload failed.
        if (property_exists($this, $name)) {
            return $this->$name;
        }
        foreach (get_object_vars($this) as $prop => $_) {
            if (strcasecmp((string) $prop, $name) === 0) {
                return $this->$prop;
            }
        }

        throw new \BadMethodCallException("Call to undefined method " . __CLASS__ . "::$name()");
    }
}
