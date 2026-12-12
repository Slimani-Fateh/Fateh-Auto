<?php
declare(strict_types=1);

function normalizePhone(string $value): ?string
{
    $arabic = preg_split('//u', '٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY);
    $persian = preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY);
    $digits = range(0, 9);
    $number = strtr(trim($value), array_combine([...$arabic, ...$persian], [...$digits, ...$digits]));
    $number = preg_replace('/[\p{Zs}\t().-]/u', '', $number);
    return $number !== null && preg_match('/^\+[1-9][0-9]{6,14}\z/', $number) === 1 ? $number : null;
}

function accountRoute(PDO $db, ?array $user, string $route): ?array
{
    switch ($route) {
        case 'GET /api/session':
            return ['csrf' => $_SESSION['csrf'], 'user' => $user];

        case 'POST /api/register':
            $data = input();
            $first = field($data, 'first_name', 'First name', 2, 60);
            $last = field($data, 'last_name', 'Last name', 2, 59);
            $email = emailAddress($data);
            $phone = normalizePhone(field($data, 'phone', 'Phone number', 1, 254));
            if ($phone === null || preg_match('/^\+7[0-9]{10}\z/', $phone) !== 1) {
                throw new ApiError(422, 'Enter a Russian phone number with 10 digits after +7.');
            }
            if (($data['privacy'] ?? null) !== 'on' || ($data['terms'] ?? null) !== 'on') {
                throw new ApiError(422, 'Accept the privacy policy and site terms.');
            }
            $hash = password_hash(newPassword($data), PASSWORD_BCRYPT);
            try {
                sql($db, 'INSERT INTO users (name, email, phone, password_hash, privacy_accepted_at)
                    VALUES (?, ?, ?, ?, NOW())', ["$first $last", $email, $phone, $hash]);
            } catch (PDOException $error) {
                duplicate($error, 'This email address or phone number already has an account.');
            }
            http_response_code(201);
            return ['message' => 'Account created. You can now sign in.'];

        case 'POST /api/login':
            if ($user) {
                throw new ApiError(409, 'Sign out before using another account.');
            }
            $data = input();
            $data['login'] ??= $data['email'] ?? '';
            $login = field($data, 'login', 'Email or phone', 3, 254);
            $identity = filter_var($login, FILTER_VALIDATE_EMAIL) ? strtolower($login) : normalizePhone($login);
            if ($identity === null) {
                throw new ApiError(422, 'Enter a valid email or a full phone number with its country code.');
            }
            $password = submittedPassword($data, 'password');
            $found = sql($db, 'SELECT id, password_hash, active FROM users WHERE email = ? OR phone = ?', [$identity, $identity])->fetch();
            $fallback = '$2y$12$ykx5efIbS/4acxlRtOyqtOB3zWHJ4EWfF4MUuLiERBD/FRauq2sQu';
            if (!password_verify($password, $found['password_hash'] ?? $fallback) || !$found || !$found['active']) {
                throw new ApiError(401, 'The email, phone number or password is incorrect.');
            }
            $id = (int)$found['id'];
            atomic($db, function () use ($db, $id): void {
                sql($db, 'UPDATE users SET last_login = NOW() WHERE id = ?', [$id]);
                foreach ($_SESSION['cart'] ?? [] as $productId => $quantity) {
                    sql($db, 'INSERT INTO cart_items (user_id, product_id, quantity)
                        SELECT ?, id, ? FROM products WHERE id = ? AND available = 1
                        ON DUPLICATE KEY UPDATE quantity = GREATEST(cart_items.quantity, ?)',
                        [$id, $quantity, $productId, $quantity]);
                }
                logAction($db, $id, 'login', 'login.html');
            });
            session_regenerate_id(true);
            $_SESSION['user_id'] = $id;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            return ['csrf' => $_SESSION['csrf'], 'user' => sessionUser($db)];

        case 'POST /api/logout':
            $id = requireUser($user);
            logAction($db, $id, 'logout', 'profile.html');
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            return ['csrf' => $_SESSION['csrf'], 'user' => null];

        case 'GET /api/profile':
            requireUser($user);
            return [
                'user' => $user,
                'search_history' => $_SESSION['history'] ?? [],
                'viewed' => recentlyViewed($db),
                'cart_count' => array_sum(array_column(readCart($db, (int)$user['id']), 'quantity')),
            ];

        case 'PUT /api/profile':
            $id = requireUser($user);
            $data = input();
            $name = field($data, 'name', 'Name', 2, 120);
            $email = emailAddress($data);
            try {
                atomic($db, function () use ($db, $id, $name, $email): void {
                    sql($db, 'UPDATE users SET name = ?, email = ? WHERE id = ?', [$name, $email, $id]);
                    logAction($db, $id, 'profile_updated', 'profile.html');
                });
            } catch (PDOException $error) {
                duplicate($error, 'This email address is already in use.');
            }
            return ['message' => 'Profile updated.', 'user' => sessionUser($db)];

        case 'PUT /api/password':
            $id = requireUser($user);
            $data = input();
            $old = submittedPassword($data, 'old_password');
            $new = newPassword($data);
            atomic($db, function () use ($db, $id, $old, $new): void {
                $hash = sql($db, 'SELECT password_hash FROM users WHERE id = ? FOR UPDATE', [$id])->fetchColumn();
                if (!password_verify($old, (string)$hash)) {
                    throw new ApiError(422, 'The current password is incorrect.');
                }
                sql($db, 'UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_BCRYPT), $id]);
                sql($db, 'DELETE FROM user_sessions WHERE user_id = ? AND id <> ?', [$id, hash('sha256', session_id())]);
                logAction($db, $id, 'password_changed', 'profile.html');
            });
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            return ['message' => 'Password changed.', 'csrf' => $_SESSION['csrf']];

        case 'POST /api/feedback':
            $id = requireUser($user);
            $data = input();
            $subject = field($data, 'subject', 'Subject', 3, 120);
            $message = field($data, 'message', 'Message', 10, 2000);
            $rating = ($data['rating'] ?? '') === '' ? null : integer($data['rating'], 1, 5);
            if (($data['privacy'] ?? null) !== 'on' || ($data['terms'] ?? null) !== 'on') {
                throw new ApiError(422, 'Accept the privacy policy and site terms.');
            }
            atomic($db, function () use ($db, $id, $subject, $message, $rating): void {
                sql($db, 'INSERT INTO feedback (user_id, subject, message, rating) VALUES (?, ?, ?, ?)', [$id, $subject, $message, $rating]);
                logAction($db, $id, 'feedback_sent', 'contacts.html');
            });
            http_response_code(201);
            return ['message' => 'Your message has been sent. Check its status in your account.'];

        case 'GET /api/feedback':
            $id = requireUser($user);
            return ['feedback' => sql($db, 'SELECT id, subject, message, rating, status, created_at FROM feedback
                WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$id])->fetchAll()];

        case 'GET /api/actions':
            $id = requireUser($user);
            return ['actions' => sql($db, 'SELECT action, page, created_at FROM user_actions
                WHERE user_id = ? ORDER BY id DESC LIMIT 30', [$id])->fetchAll()];
    }
    return null;
}
