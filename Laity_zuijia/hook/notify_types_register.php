<?php
!defined('DEBUG') AND exit('Access Denied.');

if (class_exists('NotifyTypeRegistry')) {
    NotifyTypeRegistry::register('best_reply', array(
        'tab' => 'system',
        'icon' => 'medal',
        'label' => lang('ai_br_notify_action'),
        'message_callback' => function($notify, $prefetched = array()) {
            $action = lang('ai_br_notify_action');
            $message = $notify['from_username'] . ' ' . $action;
            if (!empty($notify['thread_subject'])) {
                $subject = $notify['thread_subject'];
                if (mb_strlen($subject, 'UTF-8') > 30) $subject = mb_substr($subject, 0, 30, 'UTF-8') . '...';
                $url = !empty($notify['url']) ? $notify['url'] : '';
                if ($url) {
                    $message .= ' 「' . $subject . '」';
                }
            }
            return array('summary' => $action, 'message' => $message);
        },
    ));
}
