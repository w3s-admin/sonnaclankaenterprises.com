<?php

require_once __DIR__ . '/Thumbnail.class.php';
require_once __DIR__ . '/clsS3Storage.php';

/**
 * Turns the files posted by the vehicle image forms into stored images. Used by
 * both "Save Images" (v_save_image) and "Update" (updateImage) in
 * vehicleController.php.
 *
 * A file is only reported as saved once its thumbnail AND its full-size image
 * exist, so callers never write a database row pointing at a missing file.
 */
class VehicleImage {

    const MAIN_PATH  = 'admincontent/v_img/';
    const THUMB_PATH = 'admincontent/v_img/thumb/';
    const STAGE_PATH = 'admincontent/v_img/default/';

    private static function root() {
        return dirname(__DIR__) . '/';
    }

    public static function allowedExtensions() {
        $ext = array('jpg', 'jpeg', 'png', 'gif', 'webp');
        if (function_exists('imagecreatefromavif')) {
            $ext[] = 'avif';
        }
        return $ext;
    }

    /** Value for the accept="" attribute of the file inputs. */
    public static function acceptAttribute() {
        return '.' . implode(',.', self::allowedExtensions());
    }

    private static function typeList() {
        return 'JPG, PNG, GIF, WEBP' . (function_exists('imagecreatefromavif') ? ' or AVIF' : '');
    }

    public static function formatSize($bytes) {
        return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB';
    }

    /** Largest single file PHP will accept here; 0 means no limit. */
    public static function maxFileBytes() {
        $limits = array_filter(array(
            Thumbnail::iniBytes(ini_get('upload_max_filesize')),
            Thumbnail::iniBytes(ini_get('post_max_size')),
        ));
        return $limits ? min($limits) : 0;
    }

    /** One-line hint shown under the upload forms. */
    public static function limitHint() {
        $hint = self::typeList() . '.';
        if (self::maxFileBytes() > 0) {
            $hint .= ' Up to ' . self::formatSize(self::maxFileBytes()) . ' per photo';
            $post = Thumbnail::iniBytes(ini_get('post_max_size'));
            $hint .= $post > 0 ? ', ' . self::formatSize($post) . ' in total per save.' : '.';
        }
        return $hint;
    }

    /**
     * When a request is bigger than post_max_size PHP throws away every field,
     * including the CSRF token. Returns an explanation for that case, else null.
     */
    public static function oversizedPostMessage() {
        $limit  = Thumbnail::iniBytes(ini_get('post_max_size'));
        $length = isset($_SERVER['CONTENT_LENGTH']) ? (float) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($limit <= 0 || $length <= $limit || !empty($_POST) || !empty($_FILES)) {
            return null;
        }
        return 'You sent ' . self::formatSize($length) . ' in one go, but the server accepts at most '
                . self::formatSize($limit) . ' per save. Nothing was saved. Please upload fewer or smaller photos at a time.';
    }

    /** $_FILES as a flat list of selected files; empty inputs are skipped. */
    private static function selectedFiles() {
        $files = array();
        foreach ($_FILES as $f) {
            foreach ((array) $f['name'] as $k => $name) {
                $file = array('name' => (string) $name);
                foreach (array('tmp_name', 'error', 'size') as $prop) {
                    $values = (array) $f[$prop];
                    $file[$prop] = $values[$k];
                }
                if ((int) $file['error'] !== UPLOAD_ERR_NO_FILE) {
                    $files[] = $file;
                }
            }
        }
        return $files;
    }

    /**
     * Processes every selected file.
     *
     * @param int $maxW width limit of the full-size image
     * @param int $maxH height limit of the full-size image
     * @return array 'saved'  => list of ['name', 'mpath', 'tpath', 'label']
     *               'errors' => list of plain-text messages, one per failed file
     */
    public static function processUploads($maxW, $maxH) {
        $result = array('saved' => array(), 'errors' => array());
        $files = self::selectedFiles();
        if (empty($files)) {
            $result['errors'][] = 'No image was selected. Choose a photo first.';
            return $result;
        }
        foreach ($files as $file) {
            $label = basename(str_replace('\\', '/', $file['name']));
            $error = null;
            $saved = self::processOne($file, $maxW, $maxH, $error);
            if ($saved === null) {
                $result['errors'][] = $label . ': ' . $error;
            } else {
                $saved['label'] = $label;
                $result['saved'][] = $saved;
            }
        }
        return $result;
    }

    private static function processOne($file, $maxW, $maxH, &$error) {
        switch ((int) $file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $error = 'too large. The limit is ' . self::formatSize(self::maxFileBytes()) . ' per photo.';
                return null;
            case UPLOAD_ERR_PARTIAL:
                $error = 'the upload was interrupted. Please try again.';
                return null;
            default:
                error_log('Vehicle image upload: PHP upload error ' . (int) $file['error']);
                $error = 'the server could not store the upload (error ' . (int) $file['error'] . ').';
                return null;
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::allowedExtensions(), true)) {
            $error = 'this file type is not supported. Use ' . self::typeList() . '.';
            return null;
        }
        if ((int) $file['size'] < 1) {
            $error = 'the file is empty.';
            return null;
        }

        foreach (array(self::STAGE_PATH, self::THUMB_PATH) as $dir) {
            if (!is_dir(self::root() . $dir) && !@mkdir(self::root() . $dir, 0755, true)) {
                error_log('Vehicle image upload: cannot create ' . $dir);
                $error = 'could not be saved. The server cannot write to its image folder.';
                return null;
            }
        }

        // The stored files are always JPEG (Thumbnail's output), whatever came in.
        $base  = preg_replace('/[^a-zA-Z0-9_\-]/', '_', pathinfo($file['name'], PATHINFO_FILENAME));
        $name  = '[' . uniqid((string) mt_rand()) . ']-' . substr($base, 0, 120) . '.jpg';
        $stage = self::root() . self::STAGE_PATH . $name;
        $main  = self::root() . self::MAIN_PATH . $name;
        $thumb = self::root() . self::THUMB_PATH . $name;

        if (!@move_uploaded_file($file['tmp_name'], $stage)) {
            error_log('Vehicle image upload: cannot move upload into ' . self::STAGE_PATH);
            $error = 'could not be saved. The server cannot write to its image folder.';
            return null;
        }

        $code = self::resize($stage, $thumb, 350, 200, 'img_watermark_thumb');
        if ($code === '') {
            $code = self::resize($stage, $main, $maxW, $maxH, 'img_watermark');
        }
        @unlink($stage);

        if ($code !== '') {
            self::removeFile($thumb);
            self::removeFile($main);
            error_log('Vehicle image upload: resize failed (' . $code . ') for ' . $name);
            $messages = array(
                'unsupported' => 'this is not a supported image. Use ' . self::typeList() . '.',
                'corrupt'     => 'the image is damaged and could not be read.',
                'memory'      => 'the picture dimensions are too large to process. Please resize it and try again.',
                'write'       => 'could not be saved. The server cannot write to its image folder.',
            );
            $error = isset($messages[$code]) ? $messages[$code] : 'could not be processed.';
            return null;
        }

        return self::store($name, $main, $thumb);
    }

    /** @return string '' on success, otherwise Thumbnail's error code */
    private static function resize($from, $to, $w, $h, $watermarkKey) {
        $thumb = new Thumbnail($from);
        if (!$thumb->isLoaded()) {
            return $thumb->error_code;
        }
        $watermark = isset($_SESSION['app_pro'][$watermarkKey]) ? trim((string) $_SESSION['app_pro'][$watermarkKey]) : '';
        $thumb->img_watermark = $watermark === '' ? '' : self::root() . $watermark;
        $thumb->img_watermark_Valing = 'BOTTOM';
        $thumb->img_watermark_Haling = 'RIGHT';
        $thumb->quality = 90;
        $thumb->size($w, $h);
        $thumb->process();
        return $thumb->save($to) ? '' : $thumb->error_code;
    }

    /** Moves the pair to S3 when configured; otherwise, or if S3 fails, keeps it local. */
    private static function store($name, $main, $thumb) {
        $saved = array('name' => $name, 'mpath' => self::MAIN_PATH, 'tpath' => self::THUMB_PATH);
        if (!S3Storage::isConfigured()) {
            return $saved;
        }
        $mainUp  = S3Storage::uploadSplit($main, 'vehicles/main', $name, 'image/jpeg');
        $thumbUp = $mainUp ? S3Storage::uploadSplit($thumb, 'vehicles/thumb', $name, 'image/jpeg') : null;
        if ($mainUp && $thumbUp) {
            self::removeFile($main);
            self::removeFile($thumb);
            $saved['mpath'] = $mainUp['path'];
            $saved['tpath'] = $thumbUp['path'];
        } elseif ($mainUp) {
            S3Storage::deleteByUrl($mainUp['path'] . $name);
        }
        return $saved;
    }

    private static function removeFile($path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** Deletes both files of an image given as a processUploads() entry or an advert_images row. */
    public static function deleteFiles($image) {
        $name = isset($image['image_name']) ? $image['image_name'] : (isset($image['name']) ? $image['name'] : '');
        if ($name === '') {
            return;
        }
        CommonBase::deleteStoredFile($image['tpath'] . $name, self::root());
        CommonBase::deleteStoredFile($image['mpath'] . $name, self::root());
    }

    /** Escaped HTML for the message box. */
    public static function errorHtml($errors) {
        return implode('<br />', array_map(function ($e) {
            return htmlspecialchars($e, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $errors));
    }
}
