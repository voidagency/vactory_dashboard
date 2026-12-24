<?php

namespace Drupal\Tests\vactory_dashboard;

use Drupal\Core\File\FileSystem;

/**
 * The file system of the core, for the uploads of a Kernel test.
 *
 * A Kernel test sends its uploads through the HTTP kernel without a real HTTP
 * upload: move_uploaded_file() refuses their files. This file system moves
 * them as any file; the rest of the upload is the code of the site.
 */
class KernelUploadFileSystem extends FileSystem {

  /**
   * {@inheritdoc}
   */
  public function moveUploadedFile($filename, $uri) {
    // The site directory of a Kernel test is a virtual file system: copy.
    return copy($filename, $uri) && unlink($filename);
  }

}
