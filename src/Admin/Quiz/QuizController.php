<?php

declare(strict_types=1);

namespace Examenanto\Admin\Quiz;

use Examenanto\Question\QuestionRepository;
use Examenanto\Quiz\QuizRepository;

if (!defined('ABSPATH')) {
    exit;
}

class QuizController
{
    private QuizRepository $repository;
    private QuestionRepository $questions;

    public function __construct()
    {
        add_action('admin_post_examenanto_save_quiz', array($this, 'save'));
        add_action('admin_post_examenanto_delete_quiz', array($this, 'delete'));
        add_action('admin_post_examenanto_duplicate_quiz', array($this, 'duplicate'));

        $this->repository = new QuizRepository();
        $this->questions = new QuestionRepository();

        add_action(
            'admin_post_eas_save_quiz',
            array(
                $this,
                'save'
            )
        );

        add_action(
            'admin_post_eas_delete_quiz',
            array(
                $this,
                'delete'
            )
        );

        add_action(
            'admin_post_eas_duplicate_quiz',
            array(
                $this,
                'duplicate'
            )
        );
    }

    public function index(): void
    {
        // This only selects which read-only admin view to display; it does not change data.
        // State-changing operations use dedicated callbacks with nonce verification.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reject non-string navigation input before sanitizing the accepted value.
        $submitted_action = isset($_GET['action']) && is_string($_GET['action'])
            ? sanitize_key(wp_unslash($_GET['action']))
            : '';
        $action = $submitted_action;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (
            $action === 'bank'
            &&
            isset($_GET['quiz_id']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bank view; no state-changing action.
        ) {
            // The bank view is read-only; the helper unslashes and validates the ID.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $quiz_id = $this->validated_positive_request_id('quiz_id', $_GET);


            $quiz = $this->repository->find(
                $quiz_id
            );

            if (!$quiz) {
                wp_die(
                    esc_html__('Quiz not found.', 'eas-quiz')
                );
            }

            $questions =
                $this->questions->all_by_quiz(
                    $quiz_id
                );

            foreach ($questions as &$question) {
                $question['pages'] =
                    $this->questions->pages_for_question(
                        (int) $question['id']
                    );
            }

            unset($question);

            $quiz_title =
                $quiz['title'] ?? '';

            require EAS_PLUGIN_DIR .
                'views/admin/questions/bank.php';

            return;
        }

        $quizzes = $this->repository->all();

        foreach ($quizzes as &$quiz) {
            $quiz['page_count'] = (int) $this->repository->page_count(
                (int) $quiz['id']
            );

            $quiz['question_count'] = (int) $this->repository->question_count(
                (int) $quiz['id']
            );

            $quiz['total_points'] = (float) $this->repository->max_points(
                (int) $quiz['id']
            );
        }

        unset($quiz);

        require EAS_PLUGIN_DIR .
            'views/admin/quizzes/list.php';
    }

    public function form(): void
    {
        $quiz = null;

        require EAS_PLUGIN_DIR .
            'views/admin/quizzes/form.php';
    }

    public function edit(): void
    {
        // Loading the edit form is read-only; the helper unslashes and validates the ID.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $id = $this->validated_positive_request_id('id', $_GET);


        $quiz = $this->repository->find(
            $id
        );

        if (!$quiz) {
            wp_die(
                esc_html__('Quiz not found.', 'eas-quiz')
            );
        }

        require EAS_PLUGIN_DIR .
            'views/admin/quizzes/form.php';
    }

    public function save(): void
    {
        $this->require_admin_capability();

        check_admin_referer(
            'eas_save_quiz'
        );

        // WordPress slashes request data; unslash once before validation and sanitization.
        $post = wp_unslash($_POST);

        /*
         * Validate quiz settings on the server. HTML form constraints
         * can be bypassed by submitting a direct request.
         */
        $submitted_attempts = $post['attempts_allowed'] ?? 1;

        if (!is_scalar($submitted_attempts)) {
            wp_die(
                esc_html__('Invalid attempts allowed value.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        $attempts_allowed = filter_var(
            (string) $submitted_attempts,
            FILTER_VALIDATE_INT
        );

        if ($attempts_allowed === false || $attempts_allowed < 0) {
            wp_die(
                esc_html__('Attempts allowed must be a non-negative whole number.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        $submitted_time_limit = $post['time_limit'] ?? 0;

        if (!is_scalar($submitted_time_limit)) {
            wp_die(
                esc_html__('Invalid time limit.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        $time_limit = filter_var(
            (string) $submitted_time_limit,
            FILTER_VALIDATE_INT
        );

        if ($time_limit === false || $time_limit < 0) {
            wp_die(
                esc_html__('Time limit must be a non-negative whole number.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        /*
         * Validate the quiz ID separately from the settings. A missing ID
         * means create; a supplied malformed ID must not become a new quiz.
         */
        if (array_key_exists('quiz_id', $post)) {
            $submitted_quiz_id = $post['quiz_id'];

            if (!is_scalar($submitted_quiz_id)) {
                wp_die(
                    esc_html__('Invalid quiz ID.', 'eas-quiz'),
                    '',
                    array('response' => 400)
                );
            }

            $id = filter_var(
                (string) $submitted_quiz_id,
                FILTER_VALIDATE_INT
            );

            if ($id === false || $id < 0) {
                wp_die(
                    esc_html__('Invalid quiz ID.', 'eas-quiz'),
                    '',
                    array('response' => 400)
                );
            }
        } else {
            $id = 0;
        }

        if ($id > 0 && !$this->repository->find($id)) {
            wp_die(
                esc_html__('Quiz not found.', 'eas-quiz'),
                '',
                array('response' => 404)
            );
        }

        /*
         * Reject array/object-shaped text fields before passing them to
         * WordPress sanitizers, which expect strings.
         */
        $submitted_title = $post['title'] ?? '';
        $submitted_description = $post['description'] ?? '';

        if (!is_scalar($submitted_title) || !is_scalar($submitted_description)) {
            wp_die(
                esc_html__('Invalid quiz title or description.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        /*
         * Checkbox fields may be omitted when unchecked, but if supplied
         * they must be scalar values rather than crafted arrays.
         */
        foreach (array('backward_navigation', 'shuffle_options') as $checkbox_field) {
            if (
                array_key_exists($checkbox_field, $post)
                && !is_scalar($post[$checkbox_field])
            ) {
                wp_die(
                    esc_html__('Invalid quiz option.', 'eas-quiz'),
                    '',
                    array('response' => 400)
                );
            }
        }

        $data = array(
            'title' => sanitize_text_field(
                (string) $submitted_title
            ),
            'description' => wp_kses_post(
                (string) $submitted_description
            ),
            'attempts_allowed' => $attempts_allowed,
            'time_limit' => $time_limit,
            'backward_navigation' => isset(
                $post['backward_navigation']
            ) ? 1 : 0,
            'shuffle_options' => isset(
                $post['shuffle_options']
            ) ? 1 : 0,
            'updated_at' => current_time(
                'mysql'
            )
        );

        if ($id > 0) {
            $this->repository->update(
                $id,
                $data
            );
        } else {
            $data['created_by'] = get_current_user_id();

            $data['created_at'] = current_time(
                'mysql'
            );

            $this->repository->create(
                $data
            );
        }

        wp_safe_redirect(
            admin_url(
                'admin.php?page=examenanto-quizzes'
            )
        );

        exit;
    }

    public function duplicate(): void
    {
        $this->require_admin_capability();

        // The ID is validated before it is used to build the action-specific nonce;
        // the nonce is verified before duplication occurs.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $id = $this->validated_positive_request_id('id', $_GET);

        check_admin_referer(
            'eas_duplicate_quiz_' . $id
        );

        $new_id = $this->repository->duplicate(
            $id
        );

        if ($new_id <= 0) {
            wp_die(
                esc_html__('Quiz duplication failed.', 'eas-quiz')
            );
        }

        wp_safe_redirect(
            admin_url(
                'admin.php?page=examenanto-quizzes'
            )
        );

        exit;
    }

    public function delete(): void
    {
        $this->require_admin_capability();

        // The ID is validated before it is used to build the action-specific nonce;
        // the nonce is verified before deletion occurs.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $id = $this->validated_positive_request_id('id', $_GET);

        check_admin_referer(
            'eas_delete_quiz_' . $id
        );

        $this->repository->delete(
            $id
        );

        wp_safe_redirect(
            admin_url(
                'admin.php?page=examenanto-quizzes'
            )
        );

        exit;
    }


    /**
     * Read a strictly positive integer ID from a request array.
     *
     * Reject malformed values rather than allowing PHP casts to reinterpret
     * decimals, negative numbers, arrays, or oversized numeric strings.
     */
    private function validated_positive_request_id(string $key, array $request): int
    {
        if (!array_key_exists($key, $request) || !is_scalar($request[$key])) {
            wp_die(
                esc_html__('Invalid quiz ID.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        $value = filter_var(
            (string) wp_unslash($request[$key]),
            FILTER_VALIDATE_INT
        );

        if ($value === false || $value <= 0) {
            wp_die(
                esc_html__('Invalid quiz ID.', 'eas-quiz'),
                '',
                array('response' => 400)
            );
        }

        return $value;
    }

    private function require_admin_capability(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(
                esc_html__('You do not have permission to perform this action.', 'eas-quiz'),
                '',
                array('response' => 403)
            );
        }
    }
}
