<?php
/** Run with php tests/security/chunked_upload.php. Uses only a loopback test server. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$repo = dirname(__DIR__, 2);
$lab = sys_get_temp_dir() . '/letodms-upload-test-' . bin2hex(random_bytes(8));
mkdir($lab);
foreach (array('inc', 'op', 'staging') as $dir) mkdir($lab . '/' . $dir);
$stub = <<<'PHP'
<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');
const M_READWRITE = 2;
const M_ALL = 3;
function getMLText($text, $args = array()) { return $text; }
function checkFormKey($form) { return ($_POST['formtoken'] ?? '') === 'test-' . $form; }
function add_log_line($text) {}
class UI {
    function __construct($theme) {}
    function exitError($title, $message) { echo $message; exit; }
}
class TestObject {
    function getAccessMode($user) { return (int) ($_POST['testAccess'] ?? 2); }
    function getFolder() { return $this; }
    function getName() { return 'test'; }
    function getID() { return 1; }
    function isLocked() { return ($_POST['testLocked'] ?? '') === '1'; }
    function getLockingUser() { return new class { function getID() { return 99; } }; }
    function setLocked($state) {}
    function getReadAccessList() { return array('users'=>array(), 'groups'=>array()); }
    function getMandatoryReviewers() { return array(); }
    function getMandatoryApprovers() { return array(); }
    function addDocument(...$args) { return $this->record($args[6]); }
    function addDocumentFile(...$args) { return $this->record($args[3]); }
    function addContent(...$args) { return $this->record($args[2]); }
    function record($file) {
        if (isset($_POST['testCrash'])) throw new RuntimeException('Simulated document processing failure');
        file_put_contents(dirname(__DIR__) . '/records', file_get_contents($file) . "\n", FILE_APPEND);
        return false; // Stop before unrelated indexing and notification integrations.
    }
}
class TestDMS {
    function getFolder($id) { return $id === 999999 ? false : new TestObject; }
    function getDocument($id) { return $id === 999999 ? false : new TestObject; }
}
$settings = (object) array('_stagingDir'=>dirname(__DIR__) . '/staging/');
$dms = new TestDMS;
$user = new TestObject;
$notifier = false;
PHP;
file_put_contents($lab . '/inc/stub.php', $stub);
foreach (array('Settings','LogInit','Utils','ClassEmail','DBInit','Language','ClassUI','Authentication') as $name) {
    file_put_contents($lab . '/inc/inc.' . $name . '.php', '<?php require_once __DIR__ . "/stub.php";');
}
copy($repo . '/inc/inc.ChunkedUpload.php', $lab . '/inc/inc.ChunkedUpload.php');
$endpoints = array('AddMultiDocument'=>'adddocument', 'AddFile2'=>'addfile', 'UpdateDocument2'=>'updatedocument');
foreach ($endpoints as $name=>$form) copy($repo . '/op/op.' . $name . '.php', $lab . '/op/op.' . $name . '.php');
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$socket) throw new RuntimeException($error);
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open(array(PHP_BINARY, '-S', $address, '-t', $lab),
    array(0=>array('pipe','r'), 1=>array('file',$lab . '/server.log','a'), 2=>array('file',$lab . '/server.log','a')), $pipes, $lab);
if (!is_resource($process)) throw new RuntimeException('Cannot start test server');
fclose($pipes[0]);
$checks = 0;
function verify($condition, $message) {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function stagingSnapshot() {
    global $lab;
    $files = array();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lab . '/staging', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) $files[$file->getPathname()] = hash_file('sha256', $file->getPathname());
    ksort($files);
    return $files;
}
function requestUpload($endpoint, $overrides = array(), $payload = 'benign test data', $session = 'session-a', $includeFile = true) {
    global $address, $endpoints;
    $fields = array('formtoken'=>'test-' . $endpoints[$endpoint], 'folderid'=>'1', 'documentid'=>'1',
        'fileId'=>'test_upload', 'partitionIndex'=>'0', 'partitionCount'=>'1', 'name'=>'test.txt',
        'comment'=>'', 'reqversion'=>'1', 'sequence'=>'1', 'expires'=>'false');
    foreach ($overrides as $key=>$value) {
        if ($value === null) unset($fields[$key]); else $fields[$key] = $value;
    }
    $boundary = 'TestBoundary' . bin2hex(random_bytes(12));
    $body = '';
    foreach ($fields as $key=>$value) $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
    if ($includeFile) $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"test.txt\"\r\nContent-Type: text/plain\r\n\r\n$payload\r\n";
    $body .= "--$boundary--\r\n";
    $context = stream_context_create(array('http'=>array('method'=>'POST', 'ignore_errors'=>true, 'timeout'=>10,
        'header'=>"Content-Type: multipart/form-data; boundary=$boundary\r\nCookie: mydms_session=$session\r\n", 'content'=>$body)));
    $response = file_get_contents('http://' . $address . '/op/op.' . $endpoint . '.php', false, $context);
    preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches);
    return array((int)$matches[1], $response);
}
try {
    for ($i=0; $i<50; $i++) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($probe) { fclose($probe); break; }
        usleep(100000);
    }
    foreach ($endpoints as $endpoint=>$form) {
        $id = $endpoint === 'AddMultiDocument' ? 'folderid' : 'documentid';
        $bad = array(
            array(array('formtoken'=>null),403), array(array('formtoken'=>'wrong'),403),
            array(array($id=>'999999'),400), array(array($id=>'0'),400), array(array($id.'[]'=>'1',$id=>null),400),
            array(array('testAccess'=>'1'),403),
            array(array('fileId'=>'../../out/marker.txt'),400), array(array('fileId'=>'..\\marker'),400),
            array(array('fileId'=>'bad.php'),400), array(array('fileId'=>'bad/part'),400),
            array(array('fileId'=>null,'fileId[]'=>'x'),400),
            array(array('partitionIndex'=>'../part'),400), array(array('partitionIndex'=>'-1'),400),
            array(array('partitionIndex'=>'1'),400), array(array('partitionCount'=>'0'),400),
            array(array('partitionCount'=>'10001'),400), array(array('partitionCount'=>'1e2'),400),
            array(array('partitionCount'=>null),400)
        );
        if ($endpoint === 'UpdateDocument2') $bad[] = array(array('testLocked'=>'1'),403);
        foreach ($bad as list($fields,$expected)) {
            $before = stagingSnapshot();
            list($status,$body) = requestUpload($endpoint,$fields);
            verify($status === $expected, "$endpoint: expected $expected, got $status: $body");
            verify(stagingSnapshot() === $before, "$endpoint wrote files for a rejected request");
        }
        list($status) = requestUpload($endpoint,array(),'', 'session-a',false);
        verify($status === 400, "$endpoint accepted missing upload");
        $before = is_file($lab . '/records') ? file_get_contents($lab . '/records') : '';
        list($status,$body) = requestUpload($endpoint, array('fileId'=>'valid_' . $form), 'single-' . $form);
        verify($status === 200, "$endpoint single upload failed: $status $body");
        verify(file_get_contents($lab . '/records') === $before . 'single-' . $form . "\n", "$endpoint single upload bytes differ");
        list($status) = requestUpload($endpoint,array('fileId'=>'chunked','partitionCount'=>'2'), 'first-');
        verify($status === 200, "$endpoint first chunk failed");
        $snapshot = stagingSnapshot();
        list($status) = requestUpload($endpoint,array('fileId'=>'chunked','partitionCount'=>'2'), 'replacement');
        verify($status === 409, "$endpoint overwrote an existing chunk");
        verify(stagingSnapshot() === $snapshot, "$endpoint changed a duplicate chunk");
        list($status) = requestUpload($endpoint,array('fileId'=>'chunked','partitionCount'=>'2','partitionIndex'=>'1','testAccess'=>'1'), 'second');
        verify($status === 403, "$endpoint did not recheck permissions on a later chunk");
        verify(stagingSnapshot() === $snapshot, "$endpoint wrote a chunk after permissions were revoked");
        $before = file_get_contents($lab . '/records');
        list($status) = requestUpload($endpoint,array('fileId'=>'chunked','partitionCount'=>'2','partitionIndex'=>'1'), 'second', 'session-b');
        verify($status === 400, "$endpoint mixed chunks between sessions");
        verify(file_get_contents($lab . '/records') === $before, "$endpoint processed incomplete session upload");
        list($status) = requestUpload($endpoint,array('fileId'=>'chunked','partitionCount'=>'2','partitionIndex'=>'1',$id=>'2'), 'second');
        verify($status === 400, "$endpoint mixed chunks between destinations");
        list($status,$body) = requestUpload($endpoint,array('fileId'=>'chunked','partitionCount'=>'2','partitionIndex'=>'1'), 'second');
        verify($status === 200, "$endpoint chunk assembly failed: $status $body");
        verify(file_get_contents($lab . '/records') === $before . "first-second\n", "$endpoint chunk content mismatch");
        list($status,$body) = requestUpload($endpoint,array('fileId'=>null,'partitionCount'=>null,'partitionIndex'=>null), 'fallback');
        verify($status === 200, "$endpoint fallback upload failed: $status $body");
        $before = stagingSnapshot();
        list($status) = requestUpload($endpoint,array('fileId'=>'crash','testCrash'=>'1'));
        verify($status === 500, "$endpoint did not reach simulated processing failure");
        verify(stagingSnapshot() === $before, "$endpoint left assembled upload after processing failure");
    }
    foreach (stagingSnapshot() as $path=>$digest) verify(basename($path) === 'upload.lock', 'Uncleaned temporary upload: ' . $path);
    $log = file_get_contents($lab . '/server.log');
    verify(!preg_match('/PHP (Warning|Parse|Deprecated)/', $log), 'PHP runtime errors: ' . $log);
    verify(substr_count($log, 'PHP Fatal error:') === 3, 'Unexpected fatal errors: ' . $log);
    echo "PASS: $checks upload security checks\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    // Delete only entries under the randomly generated test directory.
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lab, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($lab);
}
