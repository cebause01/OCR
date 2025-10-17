<?php
// Direct PHP file upload test
ini_set('upload_max_filesize', '10M');
ini_set('post_max_size', '10M');
ini_set('memory_limit', '256M');

echo "<h1>Direct PHP Upload Test</h1>";
echo "<p>PHP Limits:</p>";
echo "<ul>";
echo "<li>upload_max_filesize: " . ini_get('upload_max_filesize') . "</li>";
echo "<li>post_max_size: " . ini_get('post_max_size') . "</li>";
echo "<li>memory_limit: " . ini_get('memory_limit') . "</li>";
echo "</ul>";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    echo "<h2>Upload Results:</h2>";
    echo "<p>Files received: " . count($_FILES) . "</p>";
    
    if (isset($_FILES['image'])) {
        $file = $_FILES['image'];
        echo "<p>File details:</p>";
        echo "<ul>";
        echo "<li>Name: " . $file['name'] . "</li>";
        echo "<li>Size: " . $file['size'] . " bytes</li>";
        echo "<li>Type: " . $file['type'] . "</li>";
        echo "<li>Error: " . $file['error'] . "</li>";
        echo "<li>Temp name: " . $file['tmp_name'] . "</li>";
        echo "</ul>";
        
        if ($file['error'] === UPLOAD_ERR_OK) {
            echo "<p style='color: green;'>Upload successful!</p>";
        } else {
            echo "<p style='color: red;'>Upload failed with error code: " . $file['error'] . "</p>";
        }
    } else {
        echo "<p style='color: red;'>No file uploaded</p>";
    }
} else {
    ?>
    <form method="POST" enctype="multipart/form-data">
        <p>Select a file to upload:</p>
        <input type="file" name="image" accept="image/*" required>
        <button type="submit">Upload</button>
    </form>
    <?php
}
?>
