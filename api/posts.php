<?php
require_once __DIR__ . '/config.php';

function withPostsWriteLock($operation) {
    $lockPath = __DIR__ . '/.posts.lock';
    $deadline = microtime(true) + 10;
    $lock = false;

    while ($lock === false) {
        $lock = @fopen($lockPath, 'x');
        if ($lock !== false) break;

        clearstatcache(true, $lockPath);
        $modified = @filemtime($lockPath);
        if ($modified !== false && time() - $modified > 60) {
            @unlink($lockPath);
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Blog store is busy.', 503);
        }
        usleep(25000);
    }

    try {
        fwrite($lock, (string) getmypid());
        return $operation();
    } finally {
        fclose($lock);
        @unlink($lockPath);
    }
}

function readPostsForWrite() {
    if (!file_exists(POSTS_FILE)) return [];
    $data = @file_get_contents(POSTS_FILE);
    $posts = $data === false ? null : json_decode($data, true);
    if (!is_array($posts)) throw new RuntimeException('Blog data is invalid.', 500);
    return $posts;
}

function writePostsAtomically($posts) {
    $data = json_encode($posts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($data === false) throw new RuntimeException('Failed to encode blog data.', 500);

    $temporary = POSTS_FILE . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $handle = @fopen($temporary, 'x');
    if ($handle === false) throw new RuntimeException('Failed to open temporary blog file.', 500);

    try {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $count = fwrite($handle, substr($data, $written));
            if ($count === false || $count === 0) {
                throw new RuntimeException('Failed to write blog data.', 500);
            }
            $written += $count;
        }
        if (!fflush($handle)) throw new RuntimeException('Failed to flush blog data.', 500);
        if (function_exists('fsync') && !fsync($handle)) {
            throw new RuntimeException('Failed to sync blog data.', 500);
        }
        fclose($handle);
        $handle = false;

        $permissions = @fileperms(POSTS_FILE);
        if ($permissions !== false) @chmod($temporary, $permissions & 0777);
        if (!@rename($temporary, POSTS_FILE)) {
            throw new RuntimeException('Failed to replace blog data.', 500);
        }
    } finally {
        if ($handle !== false) fclose($handle);
        if (file_exists($temporary)) @unlink($temporary);
    }
}

function runPostsWrite($operation) {
    try {
        return withPostsWriteLock($operation);
    } catch (Throwable $error) {
        error_log('Blog post write failed: ' . $error->getMessage());
        $status = $error->getCode() === 503 ? 503 : 500;
        http_response_code($status);
        echo json_encode(['error' => $status === 503 ? 'Blog store is busy.' : 'Could not save blog post.']);
        exit();
    }
}

$method = $_SERVER['REQUEST_METHOD'];

// GET: public, no auth needed
if ($method === 'GET') {
    $posts = readPosts();

    // Single post by slug
    if (isset($_GET['slug'])) {
        $slug = $_GET['slug'];
        foreach ($posts as $post) {
            if ($post['slug'] === $slug) {
                echo json_encode($post);
                exit();
            }
        }
        http_response_code(404);
        echo json_encode(['error' => 'Post not found']);
        exit();
    }

    echo json_encode($posts);
    exit();
}

// All other methods require auth
checkAuth();

$input = json_decode(file_get_contents('php://input'), true);

// POST: create new post
if ($method === 'POST') {
    if (empty($input['title']) || empty($input['content'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Title and content are required']);
        exit();
    }

    $post = runPostsWrite(function() use ($input) {
        $posts = readPostsForWrite();
        $slug = !empty($input['slug']) ? $input['slug'] : generateSlug($input['title']);

        // Ensure unique slug
        $baseSlug = $slug;
        $counter = 1;
        while (array_filter($posts, function($p) use ($slug) { return $p['slug'] === $slug; })) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        $post = [
            'slug' => $slug,
            'title' => $input['title'],
            'excerpt' => $input['excerpt'] ?? '',
            'category' => $input['category'] ?? 'Web Design',
            'date' => $input['date'] ?? date('F j, Y'),
            'readTime' => $input['readTime'] ?? '5 min read',
            'author' => $input['author'] ?? 'Christopher Segun Ekundayo',
            'featured' => $input['featured'] ?? false,
            'image' => $input['image'] ?? '',
            'content' => $input['content'],
        ];

        array_unshift($posts, $post);
        writePostsAtomically($posts);
        return $post;
    });

    http_response_code(201);
    echo json_encode($post);
    exit();
}

// PUT: update existing post
if ($method === 'PUT') {
    if (empty($input['slug'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Slug is required']);
        exit();
    }

    $found = runPostsWrite(function() use ($input) {
        $posts = readPostsForWrite();
        $found = false;
        foreach ($posts as &$post) {
            if ($post['slug'] === $input['slug']) {
                if (isset($input['title'])) $post['title'] = $input['title'];
                if (isset($input['excerpt'])) $post['excerpt'] = $input['excerpt'];
                if (isset($input['category'])) $post['category'] = $input['category'];
                if (isset($input['date'])) $post['date'] = $input['date'];
                if (isset($input['readTime'])) $post['readTime'] = $input['readTime'];
                if (isset($input['author'])) $post['author'] = $input['author'];
                if (isset($input['featured'])) $post['featured'] = $input['featured'];
                if (isset($input['content'])) $post['content'] = $input['content'];
                if (array_key_exists('image', $input)) $post['image'] = $input['image'];
                $found = true;
                break;
            }
        }
        unset($post);
        if ($found) writePostsAtomically($posts);
        return $found;
    });

    if (!$found) {
        http_response_code(404);
        echo json_encode(['error' => 'Post not found']);
        exit();
    }

    echo json_encode(['success' => true]);
    exit();
}

// DELETE: remove post
if ($method === 'DELETE') {
    if (empty($input['slug'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Slug is required']);
        exit();
    }

    runPostsWrite(function() use ($input) {
        $posts = readPostsForWrite();
        $posts = array_values(array_filter($posts, function($p) use ($input) {
            return $p['slug'] !== $input['slug'];
        }));
        writePostsAtomically($posts);
    });
    echo json_encode(['success' => true]);
    exit();
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
