<?php
!defined('DEBUG') AND exit('Access Denied.');

// 兼容旧版存量通知：v1.0.11 及以前打赏通知 type=laity_tip 且未注册，
// 核心消息页只显示兜底标签「通知」并归入「其他」tab。
// 注册后旧通知归入「系统」tab、标签显示「打赏通知」；
// 新通知（v1.0.12 起）直接以系统通知发送（from_uid=0, type=system）。
if (class_exists('NotifyTypeRegistry')) {
    NotifyTypeRegistry::register('laity_tip', array(
        'tab'   => 'system',
        'icon'  => 'coin',
        'label' => lang('laity_tip_notify_label'),
        'message_callback' => function($notify, $prefetched = array()) {
            $message = !empty($notify['message']) ? $notify['message'] : (!empty($notify['content']) ? $notify['content'] : '');
            return array(
                'summary' => lang('laity_tip_notify_label'),
                'message' => $message,
            );
        },
    ));
}
