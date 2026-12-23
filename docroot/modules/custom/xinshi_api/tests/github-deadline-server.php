<?php

/**
 * @file
 * Generates disposable slow and oversized HTTP responses for deadline tests.
 */

$mode = $_GET['mode'];
if ($mode === 'headers') {
  usleep(7500000);
}
header('Content-Type: application/json');
$body = json_encode(['full_name' => 'acme/repo', 'private' => FALSE, 'stargazers_count' => 99]);
if ($mode === 'large' || $mode === 'gzip') {
  $body .= str_repeat(' ', 65537);
}
if ($mode === 'gzip') {
  header('Content-Encoding: gzip');
  $body = gzencode($body);
}
if ($mode === 'body') {
  foreach (str_split($body, (int) ceil(strlen($body) / 10)) as $chunk) {
    echo $chunk;
    flush();
    usleep(800000);
  }
}
else {
  echo $body;
}
