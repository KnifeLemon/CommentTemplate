<?php

namespace KnifeLemon\CommentTemplate;

use MatthiasMullie\Minify;

/**
 * AssetCompiler handles the compilation and minification of CSS and JavaScript assets.
 */
class AssetCompiler
{
    private string $publicPath;
    private string $skinPath;
    private int $layoutModifyTime;
    private string $assetPath;
    private array $data;
    private bool $cacheBusting;
    private string $layoutName;
    /** @var array<string, true>|null Directive tokens written in template files (null: every directive in the HTML) */
    private ?array $trusted;

    public function __construct(string $publicPath, string $skinPath, int $layoutModifyTime = 0, string $assetPath = 'assets', array $data = [], bool $cacheBusting = false, string $layoutName = '', ?array $trusted = null)
    {
        $this->publicPath = $publicPath;
        $this->skinPath = $skinPath;
        $this->layoutModifyTime = $layoutModifyTime;
        $this->data = $data;
        $this->cacheBusting = $cacheBusting;
        $this->layoutName = $layoutName;
        $this->trusted = $trusted;

        // Support both relative and absolute asset paths
        if (strpos($assetPath, DIRECTORY_SEPARATOR) !== false || strpos($assetPath, '/') !== false) {
            // Absolute path - extract relative part from publicPath
            $this->assetPath = str_replace($publicPath, '', $assetPath);
            $this->assetPath = trim($this->assetPath, '/\\');
        } else {
            // Relative path
            $this->assetPath = trim($assetPath, '/\\');
        }
    }

    /**
     * Compile assets and inject them into HTML
     *
     * @param string $assetType Asset type constant
     * @param string $templatePath Template file path
     * @param string $html HTML content to modify
     * @param array $patterns Regex patterns for asset detection
     * @return void
     */
    public function compileAssets(string $assetType, string $templatePath, string &$html, array $patterns): void
    {
        $assetExtension = AssetType::getExtension($assetType);
        $pathInfo = $this->getDirAndFileName($templatePath);

        $appendFileName = $this->getAppendFileName($assetType);
        
        // Hashed Directory
        $hashedDir = $this->hashMurmur3($pathInfo['dir']);

        // Create Cache Compile Path
        $cachePath = $this->createParentPaths($this->assetPath . DIRECTORY_SEPARATOR . $assetExtension . DIRECTORY_SEPARATOR . $hashedDir);

        if (!AssetType::isSingleType($assetType)) {
            $this->compileMultipleAssets($assetType, $assetExtension, $pathInfo, $cachePath, $appendFileName, $templatePath, $html, $patterns);
        } else {
            $this->compileSingleAssets($assetType, $assetExtension, $cachePath, $appendFileName, $html, $patterns);
        }
    }

    /**
     * Compile multiple assets into a single minified file
     */
    private function compileMultipleAssets(string $assetType, string $assetExtension, array $pathInfo, string $cachePath, string $appendFileName, string $templatePath, string &$html, array $patterns): void
    {
        // create one fileName for all files
        // The layout name is part of the key: a template rendered through two different
        // layouts pulls in two different asset sets, so each must get its own bundle file.
        $hashedFileName = $this->hashMurmur3($appendFileName . $pathInfo['name'] . $this->getLayoutKey());

        $minifier = null;
        if ($assetType === AssetType::CSS) {
            $minifier = new Minify\CSS();
        } else {
            $minifier = new Minify\JS();
        }

        $files = $this->getAssetFiles($html, $patterns[$assetType]);
        
        // Only process if there are files to compile
        if (empty($files)) {
            return;
        }

        foreach ($files as $file) {
            // Read file content and process asset directives
            $fileContent = file_get_contents($file);
            $processedContent = $this->processAssetDirectives($fileContent);
            
            // Add processed content directly as string to avoid path rewriting by minifier
            $minifier->add($processedContent);
        }

        // Minify 처리와 파일 저장 처리부
        $minifiedPath = $cachePath . DIRECTORY_SEPARATOR . $hashedFileName . '.' . $assetExtension;
        $minifiedUrl = str_replace($this->publicPath, '', $minifiedPath);
        $minifiedUrl = str_replace(DIRECTORY_SEPARATOR, '/', $minifiedUrl);

        $minifiedContent = $minifier->minify();

        $this->saveFileIfNecessary($minifiedPath, $minifiedContent, $files, $templatePath);

        // Append cache busting query string
        if ($this->cacheBusting && file_exists($minifiedPath)) {
            $minifiedUrl .= '?' . filemtime($minifiedPath);
        }

        // Log compilation (combined files)
        if ($assetType === AssetType::CSS) {
            $originalSize = array_sum(array_map('filesize', $files));
            TemplateLogger::logCssCompilation($files, $originalSize, strlen($minifiedContent), $minifiedPath, false);
        } else {
            $originalSize = array_sum(array_map('filesize', $files));
            $options = [
                'async' => in_array($assetType, [AssetType::JS_ASYNC, AssetType::JS_TOP_ASYNC]),
                'defer' => in_array($assetType, [AssetType::JS_DEFER, AssetType::JS_TOP_DEFER]),
                'position' => in_array($assetType, [AssetType::JS_TOP, AssetType::JS_TOP_ASYNC, AssetType::JS_TOP_DEFER]) ? 'top' : 'bottom',
            ];
            TemplateLogger::logJsCompilation($files, $originalSize, strlen($minifiedContent), $minifiedPath, $options, false);
        }

        $this->injectAssetHtml($assetType, $minifiedUrl, $html);
    }

    /**
     * Compile single assets (no minification)
     */
    private function compileSingleAssets(string $assetType, string $assetExtension, string $cachePath, string $appendFileName, string &$html, array $patterns): void
    {
        $files = $this->getAssetFiles($html, $patterns[$assetType]);
        
        // Only process if there are files to compile
        if (empty($files)) {
            return;
        }
        
        foreach ($files as $file) {
            $singleAsset = file_get_contents($file);
            
            // Process asset directives in the file content
            $processedAsset = $this->processAssetDirectives($singleAsset);

            // get file safefilename
            $hashedFileName = $this->hashMurmur3($appendFileName . $this->getDirAndFileName($file)['name']);

            // Save
            $singleAssetPath = $cachePath . DIRECTORY_SEPARATOR . $hashedFileName . '.' . $assetExtension;
            $singleAssetUrl = str_replace($this->publicPath, '', $singleAssetPath);
            $singleAssetUrl = str_replace(DIRECTORY_SEPARATOR, '/', $singleAssetUrl);

            // if file exists And modify time is older than source file
            if (!file_exists($singleAssetPath) || filemtime($singleAssetPath) < filemtime($file)) {
                file_put_contents($singleAssetPath, $processedAsset);
            }

            // Append cache busting query string
            if ($this->cacheBusting && file_exists($singleAssetPath)) {
                $singleAssetUrl .= '?' . filemtime($singleAssetPath);
            }
            
            // Log single file (no minification)
            $originalSize = filesize($file);
            $processedSize = strlen($processedAsset);
            
            if ($assetType === AssetType::CSS_SINGLE) {
                TemplateLogger::logCssCompilation([$file], $originalSize, $processedSize, $singleAssetPath, true);
            } else {
                $options = [
                    'async' => in_array($assetType, [AssetType::JS_SINGLE_ASYNC, AssetType::JS_TOP_ASYNC]),
                    'defer' => in_array($assetType, [AssetType::JS_SINGLE_DEFER, AssetType::JS_TOP_DEFER]),
                    'position' => in_array($assetType, [AssetType::JS_TOP, AssetType::JS_TOP_ASYNC, AssetType::JS_TOP_DEFER]) ? 'top' : 'bottom',
                ];
                TemplateLogger::logJsCompilation([$file], $originalSize, $processedSize, $singleAssetPath, $options, true);
            }
            
            $this->injectAssetHtml($assetType, $singleAssetUrl, $html);
        }
    }

    /**
     * Process asset directives in CSS/JS files
     *
     * @param string $content File content
     * @return string Processed content with asset URLs
     */
    private function processAssetDirectives(string $content): string
    {
        // Use the same logic as CommentTemplate for asset path calculation
        $assetTargetPath = (strpos($this->assetPath, DIRECTORY_SEPARATOR) !== false || strpos($this->assetPath, '/') !== false) 
            ? $this->assetPath 
            : $this->publicPath . DIRECTORY_SEPARATOR . $this->assetPath;
        
        // Calculate webRootPath for URL generation
        if (strpos($this->assetPath, DIRECTORY_SEPARATOR) !== false || strpos($this->assetPath, '/') !== false) {
            // Absolute path - calculate relative path from publicPath
            $webRootPath = str_replace($this->publicPath, '', $this->assetPath);
            $webRootPath = trim($webRootPath, '/\\');
        } else {
            // Relative path
            $webRootPath = $this->assetPath;
        }
        
        $assetManager = new AssetManager($this->skinPath, $assetTargetPath, $webRootPath);
        
        // Process @echo directive first (before other directives)
        $content = $this->processEchoInAsset($content, $this->data);
        
        // Process @assetDir directive (copy directory, remove comment)
        // Supports both HTML (<!--...-->) and CSS/JS (/* ... */) comment styles
        $content = preg_replace_callback(
            '/(?:<!--|\/\*)\s*@assetDir\((.*?)\)\s*(?:-->|\*\/)/',
            function($matches) use ($assetManager) {
                $path = trim($matches[1]); // Trim whitespace from path
                $assetManager->copyAsset($path);
                return ''; // Remove the directive from output
            },
            $content
        );
        
        // Process @asset directive using preg_replace_callback for safe replacement
        // Supports both HTML (<!--...-->) and CSS/JS (/* ... */) comment styles
        $content = preg_replace_callback(
            '/(?:<!--|\/\*)\s*@asset\((.*?)\)\s*(?:-->|\*\/)/',
            function($matches) use ($assetManager) {
                $path = trim($matches[1]); // Trim whitespace from path
                return $assetManager->copyAsset($path);
            },
            $content
        );

        // Process @base64 directive using preg_replace_callback for safe replacement
        // Supports both HTML (<!--...-->) and CSS/JS (/* ... */) comment styles
        $content = preg_replace_callback(
            '/(?:<!--|\/\*)\s*@base64\((.*?)\)\s*(?:-->|\*\/)/',
            function($matches) {
                $path = trim($matches[1]); // path (trim whitespace)
                $realPath = DirectiveGuard::resolveInside($this->skinPath, $path);
                if ($realPath !== null && is_file($realPath)) {
                    $data = file_get_contents($realPath);
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $mimeType = finfo_file($finfo, $realPath);
                    finfo_close($finfo);
                    return 'data:' . $mimeType . ';base64,' . base64_encode($data);
                }
                return $matches[0]; // Return original if file not found
            },
            $content
        );

        return $content;
    }

    /**
     * Process @echo directives in asset files
     *
     * @param string $content Asset content to process
     * @param array $data Template data for variable scope
     * @return string Processed content
     */
    private function processEchoInAsset(string $content, array $data): string
    {
        EchoProcessor::process($content, $data);
        return $content;
    }

    /**
     * Get the layout part of the bundle cache key
     *
     * Returns an empty string when the template has no layout, so bundle names
     * stay identical to previous versions for layout-less templates.
     *
     * @return string Cache key fragment
     */
    private function getLayoutKey(): string
    {
        if ($this->layoutName === '') {
            return '';
        }

        return '@' . trim(str_replace(['\\', '/'], '/', $this->layoutName), '/');
    }

    /**
     * Get append filename based on asset type
     */
    private function getAppendFileName(string $assetType): string
    {
        switch ($assetType) {
            case AssetType::JS_TOP:
                return 'top_';
            case AssetType::JS_TOP_ASYNC:
                return 'top_async_';
            case AssetType::JS_TOP_DEFER:
                return 'top_defer_';
            case AssetType::JS_SINGLE:
                return 'single_';
            case AssetType::JS_SINGLE_ASYNC:
                return 'single_async_';
            case AssetType::JS_SINGLE_DEFER:
                return 'single_defer_';
            case AssetType::JS:
                return 'js_';
            case AssetType::JS_ASYNC:
                return 'js_async_';
            case AssetType::JS_DEFER:
                return 'js_defer_';
            case AssetType::CSS:
                return 'css_';
            case AssetType::CSS_SINGLE:
                return 'single_css_';
            default:
                return '';
        }
    }

    /**
     * Save file if necessary based on modification times
     */
    private function saveFileIfNecessary(string $minifiedPath, string $minifiedContent, array $files, string $templatePath): void
    {
        $minifiedPathExists = file_exists($minifiedPath);
        $minifiedPathMTime = $minifiedPathExists ? filemtime($minifiedPath) : PHP_INT_MIN;
        $maxFileMTime = count($files) > 0 ? max(array_map('filemtime', $files)) : PHP_INT_MIN;
        $templatePathMTime = file_exists($templatePath) ? filemtime($templatePath) : PHP_INT_MIN;

        $fileSizeMatches = $minifiedPathExists ? strlen($minifiedContent) === filesize($minifiedPath) : false;

        if (!$minifiedPathExists || 
            ($minifiedPathMTime < $this->layoutModifyTime ||
            $minifiedPathMTime < $maxFileMTime || 
            $minifiedPathMTime < $templatePathMTime ||
            !$fileSizeMatches)) {
            file_put_contents($minifiedPath, $minifiedContent);
        }
    }

    /**
     * Inject asset HTML into the document
     */
    private function injectAssetHtml(string $assetType, string $assetUrl, string &$html): void
    {
        switch ($assetType) {
            case AssetType::CSS:
            case AssetType::CSS_SINGLE:
                $assetHtml = '<link rel="stylesheet" href="' . $assetUrl . '">';
                // inject before </head>
                if (strpos($html, "</head>") !== false) {
                    $html = str_replace("</head>", $assetHtml . "\n</head>", $html);
                } else {
                    $html = $assetHtml . $html;
                }
                break;
            case AssetType::JS:
            case AssetType::JS_ASYNC:
            case AssetType::JS_DEFER:
            case AssetType::JS_SINGLE:
            case AssetType::JS_SINGLE_ASYNC:
            case AssetType::JS_SINGLE_DEFER:
                $loadType = '';
                if (in_array($assetType, [AssetType::JS_ASYNC, AssetType::JS_SINGLE_ASYNC])) {
                    $loadType = ' async';
                } else if (in_array($assetType, [AssetType::JS_DEFER, AssetType::JS_SINGLE_DEFER])) {
                    $loadType = ' defer';
                }
                $assetHtml = '<script src="' . $assetUrl . '"' . $loadType . '></script>';
                // inject before </body>
                if (strpos($html, "</body>") !== false) {
                    $html = str_replace("</body>", $assetHtml . "\n</body>", $html);
                } else {
                    $html = $html . $assetHtml;
                }
                break;
            case AssetType::JS_TOP:
            case AssetType::JS_TOP_ASYNC:
            case AssetType::JS_TOP_DEFER:
                $loadType = '';
                if ($assetType === AssetType::JS_TOP_ASYNC) {
                    $loadType = ' async';
                } else if ($assetType === AssetType::JS_TOP_DEFER) {
                    $loadType = ' defer';
                }
                $assetHtml = '<script src="' . $assetUrl . '"' . $loadType . '></script>';
                // inject before </head>
                if (strpos($html, "</head>") !== false) {
                    $html = str_replace("</head>", $assetHtml . "\n</head>", $html);
                } else {
                    $html = $assetHtml . $html;
                }
                break;
            default:
                break;
        }
    }

    /**
     * Extract asset files from HTML and return file paths
     * Supports wildcards like *.css or folder/*.js
     * Supports optional priority ordering: <!--@js(file, 1)-->
     * - No priority: files are returned in the order they appear
     * - All prioritized: sorted by priority number (ascending)
     * - Mixed: prioritized files first (sorted), then non-prioritized in original order
     */
    private function getAssetFiles(string &$html, string $pattern): array
    {
        $filesWithPriority = [];
        $filesWithoutPriority = [];

        if (preg_match_all($pattern, $html, $matches)) {
            foreach ($matches[1] as $index => $rawPath) {
                // A directive that came from data is left as it is (never bundled)
                if ($this->trusted !== null && isset($this->trusted[$matches[0][$index]]) === false) {
                    continue;
                }

                // replace comment to empty
                $html = str_replace($matches[0][$index], '', $html);

                // Parse priority: "file, 3" -> path="file", priority=3
                $parts = array_map('trim', explode(',', $rawPath, 2));
                $path = $parts[0];
                $priority = (isset($parts[1]) && is_numeric(trim($parts[1]))) ? (int)trim($parts[1]) : null;

                // Files outside the template directory are never read
                if (DirectiveGuard::hasTraversal($path) === true) {
                    continue;
                }

                $realPath = $this->skinPath . DIRECTORY_SEPARATOR . $path;
                
                // Check if path contains wildcard
                if (strpos($path, '*') !== false) {
                    // Convert path to glob pattern
                    $globPattern = $this->skinPath . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
                    $matchedFiles = glob($globPattern);
                    
                    if ($matchedFiles) {
                        // Sort files alphabetically for consistent ordering
                        sort($matchedFiles);
                        $skinReal = realpath($this->skinPath);
                        foreach ($matchedFiles as $matchedFile) {
                            $matchedReal = realpath($matchedFile);
                            if ($skinReal === false || $matchedReal === false || DirectiveGuard::isInside($skinReal, $matchedReal) === false) {
                                continue;
                            }
                            if (is_file($matchedFile)) {
                                if ($priority !== null) {
                                    $filesWithPriority[] = ['file' => $matchedFile, 'priority' => $priority];
                                } else {
                                    $filesWithoutPriority[] = $matchedFile;
                                }
                            }
                        }
                    }
                } else {
                    // Single file path
                    if (file_exists($realPath) && DirectiveGuard::resolveInside($this->skinPath, $path) !== null) {
                        if ($priority !== null) {
                            $filesWithPriority[] = ['file' => $realPath, 'priority' => $priority];
                        } else {
                            $filesWithoutPriority[] = $realPath;
                        }
                    }
                }
            }
        }

        // Sort prioritized files by priority number (ascending)
        usort($filesWithPriority, function ($a, $b) {
            return $a['priority'] - $b['priority'];
        });

        // Prioritized files first, then non-prioritized in original order
        $result = array_map(function ($item) { return $item['file']; }, $filesWithPriority);
        return array_merge($result, $filesWithoutPriority);
    }

    /**
     * Create parent directories recursively
     */
    private function createParentPaths(string $path): string
    {
        $paths = explode(DIRECTORY_SEPARATOR, $path);
        $realPath = $this->publicPath;
        foreach ($paths as $path) {
            $realPath .= DIRECTORY_SEPARATOR . $path;
            if (!file_exists($realPath)) {
                mkdir($realPath);
            }
        }
        return $realPath;
    }

    /**
     * Get directory and filename from path
     */
    private function getDirAndFileName(string $path): array
    {
        $normalizedPath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);
        $normalizedSkinPath = rtrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $this->skinPath), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (strpos($normalizedPath, $normalizedSkinPath) === 0) {
            $normalizedPath = substr($normalizedPath, strlen($normalizedSkinPath));
        }

        $relativePath = trim(str_replace(DIRECTORY_SEPARATOR, '/', $normalizedPath), '/');
        $fileName = basename($relativePath);
        $dir = dirname($relativePath);
        if ($dir === '.') {
            $dir = '';
        }

        return [
            'dir' => $dir,
            'name' => $fileName
        ];
    }

    /**
     * Generate MurmurHash3 for string
     * @see https://stackoverflow.com/a/74506795/5317837
     */
    private function hashMurmur3(string $string): string
    {
        $string = array_values(unpack('C*', $string));
        $klen = count($string);
        $h1 = 0;
        $remainder = 0;
        $i = 0;
    
        for ($bytes = $klen - ($remainder = $klen & 3); $i < $bytes;) {
            $k1 = $string[$i] | ($string[++$i] << 8) | ($string[++$i] << 16) | ($string[++$i] << 24);
            ++$i;
            $k1 = (((($k1 & 0xffff) * 0xcc9e2d51) + (((((($k1 >= 0) ? ($k1 >> 16) : (($k1 & 0x7fffffff) >> 16) | 0x8000)) * 0xcc9e2d51) & 0xffff) << 16))) & 0xffffffff;
            $k1 = $k1 << 15 | (($k1 >= 0) ? ($k1 >> 17) : (($k1 & 0x7fffffff) >> 17) | 0x4000);
            $k1 = (((($k1 & 0xffff) * 0x1b873593) + (((((($k1 >= 0) ? ($k1 >> 16) : (($k1 & 0x7fffffff) >> 16) | 0x8000)) * 0x1b873593) & 0xffff) << 16))) & 0xffffffff;
            $h1 ^= $k1;
            $h1 = $h1 << 13 | (($h1 >= 0) ? ($h1 >> 19) : (($h1 & 0x7fffffff) >> 19) | 0x1000);
            $h1b = (((($h1 & 0xffff) * 5) + (((((($h1 >= 0) ? ($h1 >> 16) : (($h1 & 0x7fffffff) >> 16) | 0x8000)) * 5) & 0xffff) << 16))) & 0xffffffff;
            $h1 = ((($h1b & 0xffff) + 0x6b64) + (((((($h1b >= 0) ? ($h1b >> 16) : (($h1b & 0x7fffffff) >> 16) | 0x8000)) + 0xe654) & 0xffff) << 16));
        }
    
        $k1 = 0;
    
        switch ($remainder) {
            case 3:
                $k1 ^= $string[$i + 2] << 16;
    
            case 2:
                $k1 ^= $string[$i + 1] << 8;
    
            case 1:
                $k1 ^= $string[$i];
                $k1 = ((($k1 & 0xffff) * 0xcc9e2d51) + (((((($k1 >= 0) ? ($k1 >> 16) : (($k1 & 0x7fffffff) >> 16) | 0x8000)) * 0xcc9e2d51) & 0xffff) << 16)) & 0xffffffff;
                $k1 = $k1 << 15 | (($k1 >= 0) ? ($k1 >> 17) : (($k1 & 0x7fffffff) >> 17) | 0x4000);
                $k1 = ((($k1 & 0xffff) * 0x1b873593) + (((((($k1 >= 0) ? ($k1 >> 16) : (($k1 & 0x7fffffff) >> 16) | 0x8000)) * 0x1b873593) & 0xffff) << 16)) & 0xffffffff;
                $h1 ^= $k1;
        }
    
        $h1 ^= $klen;
        $h1 ^= (($h1 >= 0) ? ($h1 >> 16) : (($h1 & 0x7fffffff) >> 16) | 0x8000);
        $h1 = ((($h1 & 0xffff) * 0x85ebca6b) + (((((($h1 >= 0) ? ($h1 >> 16) : (($h1 & 0x7fffffff) >> 16) | 0x8000)) * 0x85ebca6b) & 0xffff) << 16)) & 0xffffffff;
        $h1 ^= (($h1 >= 0) ? ($h1 >> 13) : (($h1 & 0x7fffffff) >> 13) | 0x40000);
        $h1 = (((($h1 & 0xffff) * 0xc2b2ae35) + (((((($h1 >= 0) ? ($h1 >> 16) : (($h1 & 0x7fffffff) >> 16) | 0x8000)) * 0xc2b2ae35) & 0xffff) << 16))) & 0xffffffff;
        $h1 ^= (($h1 >= 0) ? ($h1 >> 16) : (($h1 & 0x7fffffff) >> 16) | 0x8000);
    
        return base_convert(sprintf("%u\n", $h1), 10, 32);
    }
}