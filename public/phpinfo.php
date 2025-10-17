<?php
echo "<h1>PHP Configuration Test</h1>";
echo "<h2>Current PHP Settings:</h2>";
echo "<ul>";
echo "<li>upload_max_filesize: " . ini_get('upload_max_filesize') . "</li>";
echo "<li>post_max_size: " . ini_get('post_max_size') . "</li>";
echo "<li>memory_limit: " . ini_get('memory_limit') . "</li>";
echo "<li>max_file_uploads: " . ini_get('max_file_uploads') . "</li>";
echo "<li>max_execution_time: " . ini_get('max_execution_time') . "</li>";
echo "</ul>";

echo "<h2>File Upload Test:</h2>";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['test_file'])) {
    $file = $_FILES['test_file'];
    echo "<p>File received: " . $file['name'] . "</p>";
    echo "<p>File size: " . $file['size'] . " bytes</p>";
    echo "<p>File error: " . $file['error'] . "</p>";
    
    if ($file['error'] === UPLOAD_ERR_OK) {
        echo "<p style='color: green;'>SUCCESS: File uploaded successfully!</p>";
    } else {
        echo "<p style='color: red;'>ERROR: Upload failed with error code " . $file['error'] . "</p>";
        $error_messages = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION => 'File upload stopped by extension'
        ];
        echo "<p>Error meaning: " . ($error_messages[$file['error']] ?? 'Unknown error') . "</p>";
    }
} else {
    ?>
    <form method="POST" enctype="multipart/form-data">
        <p>Select a file to test upload:</p>
        <input type="file" name="test_file" required>
        <button type="submit">Test Upload</button>
    </form>
    <?php
}
?>
