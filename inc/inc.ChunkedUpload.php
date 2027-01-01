<?php
/** Shared validation and staging for authenticated chunked uploads. */
function letoDMSUploadError($message, $status = 400) {
    http_response_code($status);
    echo $message;
    exit;
}

/** Return the assembled temporary file, or false while awaiting more chunks. */
function letoDMSStageUpload($settings, $scope) {
    $keys = array('fileId', 'partitionIndex', 'partitionCount');
    $present = 0;
    foreach ($keys as $key) {
        if (isset($_POST[$key])) $present++;
    }
    if ($present === 0) {
        $fileId = bin2hex(random_bytes(16));
        $index = 0;
        $count = 1;
    } else {
        if ($present !== 3 || !is_string($_POST['fileId']) ||
            !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $_POST['fileId'])) {
            letoDMSUploadError('Invalid upload identifier.');
        }
        foreach (array('partitionIndex', 'partitionCount') as $key) {
            if (!is_string($_POST[$key]) || !preg_match('/\A[0-9]{1,5}\z/D', $_POST[$key])) {
                letoDMSUploadError('Invalid upload partition.');
            }
        }
        $fileId = $_POST['fileId'];
        $index = (int) $_POST['partitionIndex'];
        $count = (int) $_POST['partitionCount'];
        if ($count < 1 || $count > 10000 || $index >= $count) {
            letoDMSUploadError('Invalid upload partition.');
        }
    }
    if (!isset($_FILES['file']) || !is_array($_FILES['file']) ||
        !isset($_FILES['file']['error'], $_FILES['file']['tmp_name']) ||
        $_FILES['file']['error'] !== UPLOAD_ERR_OK ||
        !is_string($_FILES['file']['tmp_name']) ||
        !is_uploaded_file($_FILES['file']['tmp_name'])) {
        letoDMSUploadError('Invalid uploaded file.');
    }
    $root = realpath($settings->_stagingDir);
    if ($root === false || !is_dir($root) || !is_writable($root)) {
        letoDMSUploadError('Upload staging is unavailable.', 500);
    }
    // The client never supplies any part of a filesystem name. Isolate sessions
    // and destinations; staging must be configured outside the public tree.
    $dir = $root . DIRECTORY_SEPARATOR . 'upload-' . hash('sha256', $_COOKIE['mydms_session']);
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) || realpath($dir) !== $dir) {
        letoDMSUploadError('Upload staging is unavailable.', 500);
    }
    $lockPath = $dir . DIRECTORY_SEPARATOR . 'upload.lock';
    if (is_link($lockPath)) letoDMSUploadError('Invalid staging file.', 500);
    $lock = @fopen($lockPath, 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        letoDMSUploadError('Cannot lock upload.', 500);
    }
    // Keep the lock until document processing and shutdown cleanup finish.
    register_shutdown_function(function () use ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    });
    $base = $dir . DIRECTORY_SEPARATOR . hash('sha256', $scope . ':' . $fileId . ':' . $count);
    $chunk = $base . '-' . $index;
    $out = @fopen($chunk, 'xb');
    if (!$out) letoDMSUploadError('Upload partition already exists.', 409);
    $in = @fopen($_FILES['file']['tmp_name'], 'rb');
    $copied = $in ? stream_copy_to_stream($in, $out) : false;
    if ($in) fclose($in);
    $flushed = fflush($out);
    fclose($out);
    if ($copied === false || !$flushed || $copied !== filesize($_FILES['file']['tmp_name'])) {
        @unlink($chunk);
        letoDMSUploadError('Cannot stage upload.', 500);
    }
    if ($index + 1 !== $count) return false;

    for ($i = 0; $i < $count; $i++) {
        $part = $base . '-' . $i;
        if (is_link($part) || !is_file($part)) {
            @unlink($chunk);
            letoDMSUploadError('Missing upload partition.');
        }
    }
    $assembled = tempnam($dir, 'assembled-');
    if ($assembled === false) letoDMSUploadError('Cannot assemble upload.', 500);
    register_shutdown_function(function () use ($assembled) {
        if (is_file($assembled)) @unlink($assembled);
    });
    $out = @fopen($assembled, 'wb');
    if (!$out) letoDMSUploadError('Cannot assemble upload.', 500);
    for ($i = 0; $i < $count; $i++) {
        $part = $base . '-' . $i;
        $in = @fopen($part, 'rb');
        $copied = $in ? stream_copy_to_stream($in, $out) : false;
        if ($in) fclose($in);
        if ($copied === false || $copied !== filesize($part)) {
            fclose($out);
            letoDMSUploadError('Cannot assemble upload.', 500);
        }
    }
    $flushed = fflush($out);
    fclose($out);
    if (!$flushed) letoDMSUploadError('Cannot assemble upload.', 500);
    for ($i = 0; $i < $count; $i++) unlink($base . '-' . $i);
    return $assembled;
}
