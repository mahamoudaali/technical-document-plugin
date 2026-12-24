<?php
$h = array_intersect_key( $_SERVER, array_flip( array( 'CONTENT_LENGTH', 'HTTP_CONTENT_LENGTH', 'HTTP_TRANSFER_ENCODING', 'CONTENT_TYPE', 'HTTP_EXPECT', 'SERVER_PROTOCOL' ) ) );
echo json_encode( array( 'headers' => $h, 'post' => $_POST, 'files' => $_FILES, 'raw' => strlen( file_get_contents( 'php://input' ) ) ) );
