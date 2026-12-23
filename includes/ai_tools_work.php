<?php
/**
 * AI tools: core work management — tasks (incl. deadline/priority/reorder/routine/meeting/mail-links),
 * plans, work logs & notes, work diary, people & relationships, tags, results & result logs,
 * stats, periodic reports, attachments, weather, calendar meta, BaZi analysis, and skills.
 *
 * Included by api/ai.php; handlers rely on current_user_id() (and is_admin() for admin actions).
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/activity_queries.php';
require_once __DIR__ . '/attachments_util.php';
require_once __DIR__ . '/meeting_tasks.php';
require_once __DIR__ . '/routine_tasks.php';
require_once __DIR__ . '/reports_service.php';
require_once __DIR__ . '/weather_service.php';
require_once __DIR__ . '/ai_client.php';
if (is_file(__DIR__ . '/mail/TaskMailMatcher.php')) {
    require_once __DIR__ . '/mail/TaskMailMatcher.php';
}

function ai_tools_work_definitions(): array {
    return [
        // ===== TASKS =====
        [
            'name' => 'list_tasks',
            'description' => '列出/搜索任务，返回截止日期(deadline)、优先级、重要度、必要度、地点、人物、标签、成果和常规周期状态。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'archived' => ['type' => 'integer', 'description' => '0=活跃(默认), 1=已归档'],
                    'task_type' => ['type' => 'string', 'enum' => ['general', 'meeting', 'routine'], 'description' => '任务分类：general=一般任务, meeting=会议, routine=常规性任务'],
                    'stage' => ['type' => 'string', 'enum' => ['in_progress', 'stage_complete', 'completed', 'failed'], 'description' => '按阶段筛选'],
                    'query' => ['type' => 'string', 'description' => '关键词搜索（匹配名称、描述、地点、截止日期、受益人、标签）'],
                    'sort' => ['type' => 'string', 'enum' => ['priority', 'updated'], 'description' => '排序方式：priority=按优先级升序(默认), updated=按更新时间降序'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_list_tasks',
        ],
        [
            'name' => 'get_task',
            'description' => '获取单个任务的完整详情：基本信息、截止日期、重要/必要度、常规周期、受益人、标签、成果、近期工作日志及备注、计划、产出记录、附件、关联邮件。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '任务ID']],
                'required' => ['id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_task',
        ],
        [
            'name' => 'create_task',
            'description' => '创建新任务，支持设置截止日期(deadline)、重要度、必要度、优先级、地点、任务分类、常规周期、受益人、标签和关联成果。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '任务名称（必填）'],
                    'description' => ['type' => 'string', 'description' => '任务描述'],
                    'task_type' => ['type' => 'string', 'enum' => ['general', 'meeting', 'routine'], 'description' => '任务分类：general=一般任务, meeting=会议(结束后自动完成), routine=常规性任务(可选周期提醒)'],
                    'stage' => ['type' => 'string', 'enum' => ['in_progress', 'stage_complete', 'completed', 'failed'], 'description' => '阶段（默认 in_progress）'],
                    'stage_number' => ['type' => 'integer', 'description' => '当前阶段序号（默认 1）'],
                    'priority' => ['type' => 'integer', 'description' => '优先级序号（越小越靠前，省略则排在活跃任务末尾）'],
                    'importance' => ['type' => 'integer', 'description' => '重要度 1-5（默认 3）'],
                    'necessity' => ['type' => 'integer', 'description' => '必要度 1-5（默认 3）'],
                    'deadline' => ['type' => 'string', 'description' => '截止日期：YYYY-MM-DD、"尽快"、"自由" 或留空 ""'],
                    'location' => ['type' => 'string', 'description' => '地点'],
                    'routine_freq' => ['type' => 'string', 'enum' => ['none', 'daily', 'weekly', 'monthly'], 'description' => '常规性任务周期：none=无周期, daily=每天, weekly=每周, monthly=每月'],
                    'routine_time' => ['type' => 'string', 'description' => '常规性任务固定提醒时间 HH:MM（如 09:00）'],
                    'routine_weekdays' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '每周提醒的星期几（1=周一…7=周日）'],
                    'routine_month_day' => ['type' => 'integer', 'description' => '每月提醒几号（1-31，小月自动对齐月末）'],
                    'people_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '受益人ID列表'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '标签ID列表'],
                    'result_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '关联成果ID列表'],
                ],
                'required' => ['name'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_create_task',
        ],
        [
            'name' => 'update_task',
            'description' => '更新任务（可部分更新），支持修改截止日期(deadline)、重要度、必要度、优先级、阶段、归档、分类、常规周期、地点、受益人、标签、成果等。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '任务ID（必填）'],
                    'name' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'task_type' => ['type' => 'string', 'enum' => ['general', 'meeting', 'routine'], 'description' => '任务分类：general=一般任务, meeting=会议, routine=常规性任务'],
                    'stage' => ['type' => 'string', 'enum' => ['in_progress', 'stage_complete', 'completed', 'failed']],
                    'stage_number' => ['type' => 'integer'],
                    'archived' => ['type' => 'integer', 'description' => '0=恢复活跃, 1=归档'],
                    'priority' => ['type' => 'integer', 'description' => '优先级序号（越小越靠前）'],
                    'importance' => ['type' => 'integer', 'description' => '重要度 1-5'],
                    'necessity' => ['type' => 'integer', 'description' => '必要度 1-5'],
                    'deadline' => ['type' => 'string', 'description' => '截止日期：YYYY-MM-DD、"尽快"、"自由"，传空字符串 "" 表示清除'],
                    'location' => ['type' => 'string', 'description' => '地点'],
                    'routine_freq' => ['type' => 'string', 'enum' => ['none', 'daily', 'weekly', 'monthly'], 'description' => '常规性任务周期：none/daily/weekly/monthly'],
                    'routine_time' => ['type' => 'string', 'description' => '常规性任务提醒时间 HH:MM'],
                    'routine_weekdays' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '每周提醒的星期几（1=周一…7=周日）'],
                    'routine_month_day' => ['type' => 'integer', 'description' => '每月提醒几号（1-31）'],
                    'people_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'result_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_task',
        ],
        [
            'name' => 'delete_task',
            'description' => '永久删除任务（同时清理其工作量、备注与附件）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '任务ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_task',
        ],
        [
            'name' => 'reorder_tasks',
            'description' => '原子重排活跃任务的优先级顺序。可传 ids（全部或部分活跃任务ID的新顺序；传部分ID时仅在它们原有位置之间重排，其他任务位置不变），或传 task_id + position 将单个任务移至第 position 位（从1开始）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '按目标优先级从高到低排列的任务ID列表'],
                    'task_id' => ['type' => 'integer', 'description' => '要移动的单个任务ID（与 position 配合使用）'],
                    'position' => ['type' => 'integer', 'description' => '目标排名（从 1 开始，1=最高优先级）'],
                ],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_reorder_tasks',
        ],
        [
            'name' => 'snooze_routine_task',
            'description' => '延期常规性任务的本次周期提醒（至少延期 1 小时，最多 365 天）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '常规任务ID（必填）'],
                    'days' => ['type' => 'integer', 'description' => '延期天数（非负整数，默认 0）'],
                    'hours' => ['type' => 'integer', 'description' => '延期小时数（非负整数，默认 0）'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_snooze_routine_task',
        ],
        [
            'name' => 'ignore_routine_task',
            'description' => '忽略常规性任务的本次提醒，直接推进到下一个固定周期。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '常规任务ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_ignore_routine_task',
        ],
        [
            'name' => 'match_task_mails',
            'description' => '使用 AI 比对尚未比对过的已分析邮件，自动发现并记录与指定任务相关的邮件。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['task_id' => ['type' => 'integer', 'description' => '任务ID（必填）']],
                'required' => ['task_id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_match_task_mails',
        ],
        [
            'name' => 'link_task_mail',
            'description' => '手动关联任务与邮件，或确认/排除 AI 匹配出的任务关联邮件。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（必填）'],
                    'message_id' => ['type' => 'integer', 'description' => '邮件ID（必填）'],
                    'status' => ['type' => 'string', 'enum' => ['confirmed', 'rejected', 'ai'], 'description' => 'confirmed=确认关联(默认), rejected=排除不相关, ai=恢复为AI建议'],
                    'reason' => ['type' => 'string', 'description' => '关联说明（可选）'],
                ],
                'required' => ['task_id', 'message_id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_link_task_mail',
        ],

        // ===== PLANS =====
        [
            'name' => 'list_plans',
            'description' => '查询日程计划，可按任务ID、单个日期或日期范围筛选。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => '按任务ID筛选'],
                    'date' => ['type' => 'string', 'description' => '单个日期 YYYY-MM-DD'],
                    'date_from' => ['type' => 'string', 'description' => '起始日期 YYYY-MM-DD'],
                    'date_to' => ['type' => 'string', 'description' => '结束日期 YYYY-MM-DD'],
                    'include_completed' => ['type' => 'boolean', 'description' => '是否包含已完成计划（默认 true）'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_list_plans',
        ],
        [
            'name' => 'add_plan',
            'description' => '为任务添加计划。可指定具体时间或时间段，开始和结束时间留空表示全天。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（必填）'],
                    'planned_date' => ['type' => 'string', 'description' => '计划日期 YYYY-MM-DD（必填）'],
                    'plan_time' => ['type' => 'string', 'description' => '开始时间 HH:MM（可选，留空=全天）'],
                    'plan_end_time' => ['type' => 'string', 'description' => '结束时间 HH:MM（可选，留空=单点时间）'],
                ],
                'required' => ['task_id', 'planned_date'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_add_plan',
        ],
        [
            'name' => 'update_plan',
            'description' => '修改已有计划的日期或起止时间（留空字符串表示改为全天/清除结束时间）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '计划ID（必填）'],
                    'planned_date' => ['type' => 'string', 'description' => '新日期 YYYY-MM-DD（可选）'],
                    'plan_time' => ['type' => 'string', 'description' => '开始时间 HH:MM 或 ""（可选）'],
                    'plan_end_time' => ['type' => 'string', 'description' => '结束时间 HH:MM 或 ""（可选）'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_plan',
        ],
        [
            'name' => 'complete_plan',
            'description' => '将某条计划标记为已完成（自动保留原计划记录、确保当日工作量+1、追加执行备注，并同步常规任务/会议完成状态）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '计划ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_complete_plan',
        ],
        [
            'name' => 'delete_plan',
            'description' => '取消/删除一条计划记录。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '计划ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_plan',
        ],

        // ===== WORK LOGS & NOTES =====
        [
            'name' => 'toggle_worklog',
            'description' => '切换某任务在某日期的工作量记录（有则删，无则加；常规任务到期时+1会自动清除本次提醒）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（必填）'],
                    'date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（默认今天）'],
                ],
                'required' => ['task_id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_toggle_worklog',
        ],
        [
            'name' => 'get_worklogs_by_date',
            'description' => '获取某日期的所有工作量记录（含任务名、耗时和最新备注）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（必填）']],
                'required' => ['date'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_worklogs_by_date',
        ],
        [
            'name' => 'get_worklogs_by_task',
            'description' => '获取某个任务的历史工作量记录列表（按日期倒序）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（必填）'],
                    'limit' => ['type' => 'integer', 'description' => '最多返回条数，默认 60，上限 200'],
                ],
                'required' => ['task_id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_worklogs_by_task',
        ],
        [
            'name' => 'update_worklog_duration',
            'description' => '设置或清除某条工作量记录的耗时。duration 可为时长(如 2h, 1.5h)、时间段(如 14:00-16:00)或空字符串 "" 清除。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '工作量记录ID（必填）'],
                    'duration' => ['type' => 'string', 'description' => '耗时（必填，可传 "" 清除）'],
                ],
                'required' => ['id', 'duration'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_worklog_duration',
        ],
        [
            'name' => 'get_worklog_notes',
            'description' => '获取工作量备注。传 worklog_id 读取该条记录的备注，或传 task_id 读取该任务全部历史备注。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'worklog_id' => ['type' => 'integer', 'description' => '工作量记录ID'],
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（读取该任务全部历史备注）'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_worklog_notes',
        ],
        [
            'name' => 'add_worklog_note',
            'description' => '为工作量记录添加备注。可直接传 worklog_id，或传 task_id（+ 可选 date，默认今天）自动定位当日工作量记录。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'worklog_id' => ['type' => 'integer', 'description' => '工作量记录ID（与 task_id 二选一）'],
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（未提供 worklog_id 时使用）'],
                    'date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（配合 task_id 使用，默认今天）'],
                    'content' => ['type' => 'string', 'description' => '备注内容（必填）'],
                ],
                'required' => ['content'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_add_worklog_note',
        ],
        [
            'name' => 'delete_worklog_note',
            'description' => '删除一条工作量备注（同时清理该备注的附件）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '备注ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_worklog_note',
        ],

        // ===== WORK DIARY =====
        [
            'name' => 'list_diary_entries',
            'description' => '读取工作日记（首页日历下方的独立日期记录）。可按单日、日期范围或关键词搜索；不传参数默认读取今天。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => '单个日期 YYYY-MM-DD'],
                    'date_from' => ['type' => 'string', 'description' => '起始日期 YYYY-MM-DD'],
                    'date_to' => ['type' => 'string', 'description' => '结束日期 YYYY-MM-DD'],
                    'query' => ['type' => 'string', 'description' => '关键词搜索'],
                    'limit' => ['type' => 'integer', 'description' => '最多返回条数，默认 50，上限 100'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_list_diary_entries',
        ],
        [
            'name' => 'add_diary_entry',
            'description' => '添加一条工作日记（按日期记录随想、工作纪要或问题，独立于任务）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'entry_date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（默认今天）'],
                    'content' => ['type' => 'string', 'description' => '日记内容（必填，≤10000 字）'],
                ],
                'required' => ['content'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_add_diary_entry',
        ],
        [
            'name' => 'update_diary_entry',
            'description' => '修改一条已有工作日记的内容。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '日记ID（必填）'],
                    'content' => ['type' => 'string', 'description' => '新的日记内容（必填，≤10000 字）'],
                ],
                'required' => ['id', 'content'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_diary_entry',
        ],
        [
            'name' => 'delete_diary_entry',
            'description' => '删除一条工作日记。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '日记ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_diary_entry',
        ],

        // ===== PEOPLE & RELATIONSHIPS =====
        [
            'name' => 'list_people',
            'description' => '列出所有人物（含关系、简介、重要度、有用度、亲密度）。',
            'parameters' => ['type' => 'object', 'properties' => ['archived' => ['type' => 'integer', 'description' => '0=活跃(默认), 1=已归档']]],
            'requires_confirmation' => false,
            'handler' => 'handle_list_people',
        ],
        [
            'name' => 'get_person',
            'description' => '获取单个人物的完整信息及关联任务列表。',
            'parameters' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'requires_confirmation' => false,
            'handler' => 'handle_get_person',
        ],
        [
            'name' => 'create_person',
            'description' => '创建新人物。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '姓名（必填）'],
                    'relationship' => ['type' => 'string', 'description' => '关系'],
                    'bio' => ['type' => 'string', 'description' => '简介/简历'],
                    'importance' => ['type' => 'integer', 'description' => '重要度 0-5'],
                    'usefulness' => ['type' => 'integer', 'description' => '有用度 0-5'],
                    'closeness' => ['type' => 'integer', 'description' => '亲密度 0-5'],
                ],
                'required' => ['name'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_create_person',
        ],
        [
            'name' => 'update_person',
            'description' => '更新人物信息（可归档/恢复，“我”本人不可归档）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '人物ID（必填）'],
                    'name' => ['type' => 'string'],
                    'relationship' => ['type' => 'string'],
                    'bio' => ['type' => 'string', 'description' => '简介/简历'],
                    'importance' => ['type' => 'integer', 'description' => '重要度 0-5'],
                    'usefulness' => ['type' => 'integer', 'description' => '有用度 0-5'],
                    'closeness' => ['type' => 'integer', 'description' => '亲密度 0-5'],
                    'archived' => ['type' => 'integer', 'description' => '0=活跃, 1=归档'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_person',
        ],
        [
            'name' => 'delete_person',
            'description' => '永久删除人物（“我”本人不可删除）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '人物ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_person',
        ],
        [
            'name' => 'get_relationships',
            'description' => '获取完整人际关系图谱数据（nodes 和 edges，含每人的重要度、有用度、亲密度、累计工作量和产出成果数）。',
            'parameters' => ['type' => 'object', 'properties' => []],
            'requires_confirmation' => false,
            'handler' => 'handle_get_relationships',
        ],

        // ===== TAGS =====
        [
            'name' => 'list_tags',
            'description' => '列出所有标签。',
            'parameters' => ['type' => 'object', 'properties' => ['archived' => ['type' => 'integer', 'description' => '0=活跃(默认), 1=已归档']]],
            'requires_confirmation' => false,
            'handler' => 'handle_list_tags',
        ],
        [
            'name' => 'create_tag',
            'description' => '创建新标签。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '标签名（必填）'],
                    'color' => ['type' => 'string', 'description' => '颜色 hex，如 #3B82F6'],
                ],
                'required' => ['name'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_create_tag',
        ],
        [
            'name' => 'update_tag',
            'description' => '更新标签（可改名、改色、归档/恢复）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '标签ID（必填）'],
                    'name' => ['type' => 'string'],
                    'color' => ['type' => 'string'],
                    'archived' => ['type' => 'integer'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_tag',
        ],
        [
            'name' => 'delete_tag',
            'description' => '永久删除标签。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '标签ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_tag',
        ],

        // ===== RESULTS & RESULT LOGS =====
        [
            'name' => 'list_results',
            'description' => '列出所有成果（含数量、等级和关联标签）。',
            'parameters' => ['type' => 'object', 'properties' => ['archived' => ['type' => 'integer', 'description' => '0=活跃(默认), 1=已归档']]],
            'requires_confirmation' => false,
            'handler' => 'handle_list_results',
        ],
        [
            'name' => 'get_result',
            'description' => '获取单个成果的详情（含标签、关联任务、产出记录和附件列表）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '成果ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_result',
        ],
        [
            'name' => 'create_result',
            'description' => '创建新成果（如论文、专利、项目、报告等）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '成果名称（必填）'],
                    'quantity' => ['type' => 'integer', 'description' => '数量（默认 1）'],
                    'level' => ['type' => 'string', 'description' => '等级/级别（如 SCI一区、国家级）'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '关联标签ID列表'],
                ],
                'required' => ['name'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_create_result',
        ],
        [
            'name' => 'update_result',
            'description' => '更新成果信息（名称、数量、等级、归档状态、标签）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '成果ID（必填）'],
                    'name' => ['type' => 'string'],
                    'quantity' => ['type' => 'integer'],
                    'level' => ['type' => 'string'],
                    'archived' => ['type' => 'integer', 'description' => '0=活跃, 1=归档'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_result',
        ],
        [
            'name' => 'delete_result',
            'description' => '永久删除成果（同时清理其附件）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '成果ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_result',
        ],
        [
            'name' => 'list_result_logs',
            'description' => '查询成果产出记录，可按日期、日期范围或任务ID筛选。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => '单个日期 YYYY-MM-DD'],
                    'date_from' => ['type' => 'string', 'description' => '起始日期 YYYY-MM-DD'],
                    'date_to' => ['type' => 'string', 'description' => '结束日期 YYYY-MM-DD'],
                    'task_id' => ['type' => 'integer', 'description' => '任务ID'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_list_result_logs',
        ],
        [
            'name' => 'add_result_log',
            'description' => '为任务记录一条成果产出（同时自动建立任务与成果的关联）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => '任务ID（必填）'],
                    'result_id' => ['type' => 'integer', 'description' => '成果ID（必填）'],
                    'date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（默认今天）'],
                ],
                'required' => ['task_id', 'result_id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_add_result_log',
        ],
        [
            'name' => 'delete_result_log',
            'description' => '删除一条成果产出记录。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '产出记录ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_result_log',
        ],

        // ===== STATS =====
        [
            'name' => 'get_workload_stats',
            'description' => '获取工作量排行榜（按标签汇总），支持按周期(week/month/year/all)与参考日期统计。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'period' => ['type' => 'string', 'enum' => ['all', 'week', 'month', 'year'], 'description' => '统计周期（默认 all）'],
                    'ref_date' => ['type' => 'string', 'description' => '参考日期 YYYY-MM-DD（默认今天）'],
                    'bounded' => ['type' => 'boolean', 'description' => 'true=仅统计该周期内(含结束边界)，false=从周期开始至今(默认)'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_workload_stats',
        ],
        [
            'name' => 'get_results_stats',
            'description' => '获取成果排行榜（按标签汇总），支持按周期(week/month/year/all)与参考日期统计。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'period' => ['type' => 'string', 'enum' => ['all', 'week', 'month', 'year'], 'description' => '统计周期（默认 all）'],
                    'ref_date' => ['type' => 'string', 'description' => '参考日期 YYYY-MM-DD（默认今天）'],
                    'bounded' => ['type' => 'boolean', 'description' => 'true=仅统计该周期内(含结束边界)，false=从周期开始至今(默认)'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_results_stats',
        ],
        [
            'name' => 'get_workload_detail',
            'description' => '获取某个标签下的工作量任务明细（每个任务的投入天数与受益人）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'tag_id' => ['type' => 'integer', 'description' => '标签ID（必填）'],
                    'period' => ['type' => 'string', 'enum' => ['all', 'week', 'month', 'year'], 'description' => '统计周期（默认 all）'],
                    'ref_date' => ['type' => 'string', 'description' => '参考日期 YYYY-MM-DD（默认今天）'],
                ],
                'required' => ['tag_id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_workload_detail',
        ],
        [
            'name' => 'get_results_detail',
            'description' => '获取某个标签下的成果明细（逐条成果、等级、所属任务和日期）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'tag_id' => ['type' => 'integer', 'description' => '标签ID（必填）'],
                    'period' => ['type' => 'string', 'enum' => ['all', 'week', 'month', 'year'], 'description' => '统计周期（默认 all）'],
                    'ref_date' => ['type' => 'string', 'description' => '参考日期 YYYY-MM-DD（默认今天）'],
                ],
                'required' => ['tag_id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_results_detail',
        ],
        [
            'name' => 'get_calendar_data',
            'description' => '获取某月的日历记录（工作量、成果、计划，包含归档任务和已完成计划的历史记录）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['month' => ['type' => 'string', 'description' => '月份 YYYY-MM（必填）']],
                'required' => ['month'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_calendar_data',
        ],
        [
            'name' => 'get_daily_status',
            'description' => '获取某日的详细状态（工作量、成果、计划、工作日记），归档任务的历史记录也保留，archived=1 不代表新待办。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（必填）']],
                'required' => ['date'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_daily_status',
        ],

        // ===== PERIODIC REPORTS =====
        [
            'name' => 'list_reports',
            'description' => '列出已保存的周期报告（日报/周报/月报/年报元数据）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'period_type' => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly', 'yearly'], 'description' => '按报告类型筛选（可选）'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_list_reports',
        ],
        [
            'name' => 'get_report',
            'description' => '读取某份周期报告的完整内容（Markdown 与统计数据）。可按 id 查询，或按 period_type + period_key 查询。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '报告ID'],
                    'period_type' => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly', 'yearly'], 'description' => '报告类型（未传 id 时必填）'],
                    'period_key' => ['type' => 'string', 'description' => '周期标识：日报/周报传 YYYY-MM-DD，月报传 YYYY-MM，年报传 YYYY（留空默认当前周期）'],
                    'max_chars' => ['type' => 'integer', 'description' => '正文最大返回字符数，默认 12000，上限 30000'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_report',
        ],
        [
            'name' => 'generate_report',
            'description' => '生成（或重新生成并覆盖保存）指定周期的日报/周报/月报/年报（含真实统计表与 AI 复盘分析）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'period_type' => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly', 'yearly'], 'description' => '报告类型（必填）'],
                    'period_key' => ['type' => 'string', 'description' => '周期标识：日报/周报 YYYY-MM-DD，月报 YYYY-MM，年报 YYYY（可选，默认当前周期）'],
                    'note' => ['type' => 'string', 'description' => '给报告 AI 的额外关注点说明（可选）'],
                ],
                'required' => ['period_type'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_generate_report',
        ],
        [
            'name' => 'delete_report',
            'description' => '删除一份已保存的周期报告（不影响任务/工作量/成果原始数据）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '报告ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_report',
        ],

        // ===== ATTACHMENTS =====
        [
            'name' => 'list_attachments',
            'description' => '列出某个任务、工作备注、成果、报告或邮件的附件列表。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'entity_type' => ['type' => 'string', 'enum' => ['task', 'worklog_note', 'result', 'report', 'mail_message'], 'description' => '所属对象类型（必填）'],
                    'entity_id' => ['type' => 'integer', 'description' => '所属对象ID（必填）'],
                ],
                'required' => ['entity_type', 'entity_id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_list_attachments',
        ],
        [
            'name' => 'get_attachment_text',
            'description' => '读取某个附件已提取的文本内容（PDF/DOCX/TXT/MD 等）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '附件ID（必填）'],
                    'max_chars' => ['type' => 'integer', 'description' => '最多返回字符数，默认 8000，上限 20000'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_attachment_text',
        ],
        [
            'name' => 'delete_attachment',
            'description' => '删除一条附件及其磁盘文件。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '附件ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_attachment',
        ],

        // ===== WEATHER, CALENDAR META, BAZI, SKILLS =====
        [
            'name' => 'get_weather',
            'description' => '获取指定日期的天气数据（温度、天气状况、湿度、风速）。传 fetch=true 可实时拉取并缓存该日天气。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（必填）'],
                    'fetch' => ['type' => 'boolean', 'description' => '无缓存或需刷新时从 Open-Meteo 实时拉取（默认今天自动拉取）'],
                ],
                'required' => ['date'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_weather',
        ],
        [
            'name' => 'set_weather_location',
            'description' => '设置系统的默认天气城市与经纬度（会清空旧城市天气缓存）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'city' => ['type' => 'string', 'description' => '城市名，如 上海 / Beijing（必填）'],
                    'lat' => ['type' => 'number', 'description' => '纬度（必填，-90 到 90）'],
                    'lon' => ['type' => 'number', 'description' => '经度（必填，-180 到 180）'],
                ],
                'required' => ['city', 'lat', 'lon'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_set_weather_location',
        ],
        [
            'name' => 'get_calendar_meta',
            'description' => '获取指定日期或整月的农历、节气、节假日和调休补班信息。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => '单个日期 YYYY-MM-DD'],
                    'month' => ['type' => 'string', 'description' => '整月查询 YYYY-MM'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_calendar_meta',
        ],
        [
            'name' => 'save_calendar_meta',
            'description' => '保存或更新日历元数据（农历、节气、法定节假日、调休补班标记）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'dates' => [
                        'type' => 'array',
                        'description' => '日期元数据数组（必填）',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD（必填）'],
                                'lunar_month' => ['type' => 'string'],
                                'lunar_day' => ['type' => 'string'],
                                'solar_term' => ['type' => 'string'],
                                'holiday_name' => ['type' => 'string'],
                                'is_holiday' => ['type' => 'integer', 'description' => '0 或 1'],
                                'is_workday' => ['type' => 'integer', 'description' => '调休补班：0 或 1'],
                            ],
                            'required' => ['date'],
                        ],
                    ],
                ],
                'required' => ['dates'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_save_calendar_meta',
        ],
        [
            'name' => 'get_bazi_analysis',
            'description' => '获取指定日期的八字大运/流年/流月/流日分析，或按干支 lookup 查询最近一次已保存的分析。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD'],
                    'type' => ['type' => 'string', 'enum' => ['dayun', 'liunian', 'liuyue', 'liuri'], 'description' => '分析类型'],
                    'lookup' => ['type' => 'string', 'description' => '按干支查找最新缓存，如 "dayun:丙午,liunian:丙午,liuyue:庚子"'],
                    'before' => ['type' => 'string', 'description' => '配合 lookup 使用的截止日期 YYYY-MM-DD'],
                ],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_bazi_analysis',
        ],
        [
            'name' => 'save_bazi_analysis',
            'description' => '保存或更新指定日期的八字分析（dayun/liunian/liuyue/liuri）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => '日期 YYYY-MM-DD（必填）'],
                    'type' => ['type' => 'string', 'enum' => ['dayun', 'liunian', 'liuyue', 'liuri'], 'description' => '分析类型（必填）'],
                    'period_label' => ['type' => 'string', 'description' => '时期标签，如 "大运"、"流年"、"流月"、"流日"'],
                    'gan_zhi' => ['type' => 'string', 'description' => '干支，如 "丙午"'],
                    'shi_shen' => ['type' => 'string', 'description' => '十神'],
                    'analysis' => ['type' => 'string', 'description' => 'AI解析文字（必填）'],
                ],
                'required' => ['date', 'type', 'analysis'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_save_bazi_analysis',
        ],
        [
            'name' => 'list_skills',
            'description' => '列出系统中已安装的 AI 技能及启用状态。',
            'parameters' => ['type' => 'object', 'properties' => []],
            'requires_confirmation' => false,
            'handler' => 'handle_list_skills',
        ],
        [
            'name' => 'toggle_skill',
            'description' => '启用或停用某个 AI 技能（仅管理员可用）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '技能ID（必填）'],
                    'enabled' => ['type' => 'boolean', 'description' => 'true=启用, false=停用（必填）'],
                ],
                'required' => ['id', 'enabled'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_toggle_skill',
        ],
    ];
}

// ===== SHARED VALIDATION / OWNERSHIP HELPERS =====

/** Validate task deadline: "", "尽快", "自由", or valid YYYY-MM-DD. Returns null when invalid. */
function ai_validate_deadline($raw): ?string {
    $dl = trim((string)($raw ?? ''));
    if ($dl === '' || $dl === '尽快' || $dl === '自由') return $dl;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dl) && validate_date($dl)) return $dl;
    return null;
}

function ai_validate_hhmm($raw): bool {
    $s = trim((string)($raw ?? ''));
    return $s === '' || (bool)preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $s);
}

function ai_filter_owned_ids(PDO $db, string $table, int $uid, array $ids): array {
    $clean = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
    if (!$clean) return [];
    $ph = implode(',', array_fill(0, count($clean), '?'));
    $st = $db->prepare("SELECT id FROM {$table} WHERE user_id = ? AND id IN ($ph)");
    $st->execute(array_merge([$uid], $clean));
    $owned = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $ownedSet = array_flip($owned);
    return array_values(array_filter($clean, fn($id) => isset($ownedSet[$id])));
}

function ai_attach_people(PDO $db, int $uid, int $task_id, array $people_ids): void {
    $valid = ai_filter_owned_ids($db, 'people', $uid, $people_ids);
    $db->prepare('DELETE FROM task_people WHERE task_id = ?')->execute([$task_id]);
    $stmt = $db->prepare('INSERT INTO task_people (task_id, people_id) VALUES (?, ?)');
    foreach ($valid as $pid) $stmt->execute([$task_id, $pid]);
}

function ai_attach_task_tags(PDO $db, int $uid, int $task_id, array $tag_ids): void {
    $valid = ai_filter_owned_ids($db, 'tags', $uid, $tag_ids);
    $db->prepare('DELETE FROM task_tags WHERE task_id = ?')->execute([$task_id]);
    $stmt = $db->prepare('INSERT INTO task_tags (task_id, tag_id) VALUES (?, ?)');
    foreach ($valid as $tid) $stmt->execute([$task_id, $tid]);
}

function ai_attach_task_results(PDO $db, int $uid, int $task_id, array $result_ids): void {
    $valid = ai_filter_owned_ids($db, 'results', $uid, $result_ids);
    $db->prepare('DELETE FROM task_results WHERE task_id = ?')->execute([$task_id]);
    $stmt = $db->prepare('INSERT INTO task_results (task_id, result_id) VALUES (?, ?)');
    foreach ($valid as $rid) $stmt->execute([$task_id, $rid]);
}

function ai_attach_result_tags(PDO $db, int $uid, int $result_id, array $tag_ids): void {
    $valid = ai_filter_owned_ids($db, 'tags', $uid, $tag_ids);
    $db->prepare('DELETE FROM result_tags WHERE result_id = ?')->execute([$result_id]);
    $stmt = $db->prepare('INSERT INTO result_tags (result_id, tag_id) VALUES (?, ?)');
    foreach ($valid as $tid) $stmt->execute([$result_id, $tid]);
}

function ai_purge_worklog_note_attachments(PDO $db, array $worklogIds): void {
    $worklogIds = array_values(array_filter(array_map('intval', $worklogIds)));
    if (!$worklogIds) return;
    $ph = implode(',', array_fill(0, count($worklogIds), '?'));
    $st = $db->prepare("SELECT id FROM worklog_notes WHERE worklog_id IN ($ph)");
    $st->execute($worklogIds);
    delete_attachments($db, 'worklog_note', array_column($st->fetchAll(), 'id'));
}

function ai_period_bounds(string $period, string $ref_date): array {
    $ts = strtotime($ref_date);
    if ($ts === false) $ts = time();
    $start = match ($period) {
        'week'  => date('Y-m-d', strtotime('monday this week', $ts)),
        'month' => date('Y-m-01', $ts),
        'year'  => date('Y-01-01', $ts),
        default => null,
    };
    $end = match ($period) {
        'week'  => date('Y-m-d', strtotime('sunday this week', $ts)),
        'month' => date('Y-m-t', $ts),
        'year'  => date('Y-12-31', $ts),
        default => null,
    };
    return [$start, $end];
}

function ai_task_related_mails(PDO $db, int $uid, int $taskId): array {
    $st = $db->prepare("SELECT l.message_id, l.score, l.reason, l.status, m.subject, m.from_name, m.from_email, m.msg_date, m.is_seen,
                               a.brief_title, a.priority, a.relevance, a.deadline_hint
                        FROM task_mail_links l
                        JOIN mail_messages m ON m.id = l.message_id
                        LEFT JOIN mail_analysis a ON a.message_id = m.id
                        WHERE l.task_id = ? AND l.user_id = ? AND l.status <> 'rejected' AND m.is_deleted = 0
                        ORDER BY (l.status = 'confirmed') DESC, l.score DESC, m.msg_date DESC LIMIT 50");
    $st->execute([$taskId, $uid]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        foreach (['message_id', 'score', 'is_seen', 'priority', 'relevance'] as $k) {
            if ($r[$k] !== null) $r[$k] = (int)$r[$k];
        }
    }
    unset($r);
    return $rows;
}

function ai_get_task_full(PDO $db, int $uid, int $id, bool $withDetail = false): ?array {
    $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $uid]);
    $task = $stmt->fetch();
    if (!$task) return null;

    $stmt = $db->prepare('SELECT p.id, p.name, p.relationship, p.importance FROM people p JOIN task_people tp ON p.id = tp.people_id WHERE tp.task_id = ?');
    $stmt->execute([$id]); $task['people'] = $stmt->fetchAll();

    $stmt = $db->prepare('SELECT t.id, t.name, t.color FROM tags t JOIN task_tags tt ON t.id = tt.tag_id WHERE tt.task_id = ?');
    $stmt->execute([$id]); $task['tags'] = $stmt->fetchAll();

    $stmt = $db->prepare('SELECT r.id, r.name, r.quantity, r.level FROM results r JOIN task_results tr ON r.id = tr.result_id WHERE tr.task_id = ?');
    $stmt->execute([$id]); $task['results'] = $stmt->fetchAll();

    routine_enrich_task($task);

    if ($withDetail) {
        $q = function (string $sql, array $p) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(); };
        $logs = $q('SELECT id, log_date, duration FROM work_logs WHERE task_id = ? ORDER BY log_date DESC LIMIT 30', [$id]);
        $logIds = array_map(fn($l) => (int)$l['id'], $logs);
        $byLog = [];
        if ($logIds) {
            $ph = implode(',', array_fill(0, count($logIds), '?'));
            $notes = $q("SELECT wn.id, wn.worklog_id, wn.content, wn.created_at,
                                (SELECT COUNT(*) FROM attachments at WHERE at.entity_type = 'worklog_note' AND at.entity_id = wn.id) AS attachments
                         FROM worklog_notes wn WHERE wn.worklog_id IN ($ph) ORDER BY wn.created_at ASC", $logIds);
            foreach ($notes as $n) { $n['attachments'] = (int)$n['attachments']; $byLog[(int)$n['worklog_id']][] = $n; }
        }
        foreach ($logs as &$l) { $l['id'] = (int)$l['id']; $l['notes'] = $byLog[$l['id']] ?? []; }
        unset($l);
        $task['work_logs'] = $logs;
        $cnt = $q('SELECT COUNT(*) AS n, MIN(log_date) AS first_day, MAX(log_date) AS last_day FROM work_logs WHERE task_id = ?', [$id])[0];
        $task['work_log_stats'] = ['days' => (int)$cnt['n'], 'first_day' => $cnt['first_day'], 'last_day' => $cnt['last_day']];
        $task['plans'] = $q('SELECT id, planned_date, plan_time, plan_end_time, is_completed, completed_at FROM plans WHERE task_id = ? ORDER BY planned_date DESC, plan_time ASC LIMIT 30', [$id]);
        $task['result_logs'] = $q('SELECT rl.id, rl.log_date, rl.result_id, r.name FROM result_logs rl JOIN results r ON r.id = rl.result_id WHERE rl.task_id = ? ORDER BY rl.log_date DESC LIMIT 30', [$id]);
        $task['attachments'] = $q("SELECT id, file_name, mime, size, (extracted_text IS NOT NULL AND extracted_text <> '') AS has_text, created_at FROM attachments WHERE entity_type = 'task' AND entity_id = ? AND user_id = ? ORDER BY created_at DESC", [$id, $uid]);
        try {
            $task['related_mails'] = ai_task_related_mails($db, $uid, $id);
            if (class_exists('TaskMailMatcher')) {
                $task['pending_mail_match_count'] = (new TaskMailMatcher($db, $uid))->pending($id);
            }
        } catch (Throwable $e) {
            $task['related_mails'] = [];
        }
    }
    return $task;
}

function ai_get_result_full(PDO $db, int $uid, int $id, bool $withDetail = false): ?array {
    $st = $db->prepare('SELECT * FROM results WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    $res = $st->fetch();
    if (!$res) return null;
    $st2 = $db->prepare('SELECT t.id, t.name, t.color FROM tags t JOIN result_tags rt ON t.id = rt.tag_id WHERE rt.result_id = ?');
    $st2->execute([$id]);
    $res['tags'] = $st2->fetchAll();
    if ($withDetail) {
        $st3 = $db->prepare('SELECT t.id, t.name, t.stage, t.archived FROM tasks t JOIN task_results tr ON t.id = tr.task_id WHERE tr.result_id = ? AND t.user_id = ?');
        $st3->execute([$id, $uid]);
        $res['tasks'] = $st3->fetchAll();
        $st4 = $db->prepare('SELECT rl.id, rl.task_id, t.name AS task_name, rl.log_date FROM result_logs rl JOIN tasks t ON t.id = rl.task_id WHERE rl.result_id = ? AND t.user_id = ? ORDER BY rl.log_date DESC LIMIT 30');
        $st4->execute([$id, $uid]);
        $res['result_logs'] = $st4->fetchAll();
        $st5 = $db->prepare("SELECT id, file_name, mime, size, (extracted_text IS NOT NULL AND extracted_text <> '') AS has_text, created_at FROM attachments WHERE entity_type = 'result' AND entity_id = ? AND user_id = ? ORDER BY created_at DESC");
        $st5->execute([$id, $uid]);
        $res['attachments'] = $st5->fetchAll();
    }
    return $res;
}

// ===== TASK HANDLERS =====

function handle_list_tasks(PDO $db, array $args): array {
    $uid = current_user_id();
    $archived = isset($args['archived']) ? (int)$args['archived'] : 0;
    $stage = $args['stage'] ?? null;
    $sort = ($args['sort'] ?? 'priority') === 'updated' ? 'updated' : 'priority';
    $sql = 'SELECT id, name, description, stage, stage_number, priority, importance, necessity, deadline, location, archived,
                   task_type, meeting_auto_from, routine_freq, routine_time, routine_weekdays, routine_month_day,
                   routine_next_due_at, routine_snoozed_until, created_at, updated_at
            FROM tasks WHERE archived = ? AND user_id = ?';
    $params = [$archived, $uid];
    if ($stage) {
        if (!in_array($stage, ['in_progress', 'stage_complete', 'completed', 'failed'], true)) return ['error' => 'Invalid stage'];
        $sql .= ' AND stage = ?'; $params[] = $stage;
    }
    if (isset($args['task_type'])) {
        if (!task_type_valid((string)$args['task_type'])) return ['error' => 'Invalid task type'];
        $sql .= ' AND task_type = ?'; $params[] = $args['task_type'];
    }
    $sql .= $sort === 'priority' ? ' ORDER BY priority ASC, id ASC' : ' ORDER BY updated_at DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if (!$rows) return [];

    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $peopleByTask = []; $tagsByTask = []; $resultsByTask = [];

    $sp = $db->prepare("SELECT tp.task_id, p.id, p.name, p.relationship FROM task_people tp JOIN people p ON p.id = tp.people_id WHERE tp.task_id IN ($ph)");
    $sp->execute($ids);
    foreach ($sp->fetchAll() as $p) {
        $tid = (int)$p['task_id']; unset($p['task_id']);
        $peopleByTask[$tid][] = $p;
    }
    $st = $db->prepare("SELECT tt.task_id, t.id, t.name, t.color FROM task_tags tt JOIN tags t ON t.id = tt.tag_id WHERE tt.task_id IN ($ph)");
    $st->execute($ids);
    foreach ($st->fetchAll() as $tg) {
        $tid = (int)$tg['task_id']; unset($tg['task_id']);
        $tagsByTask[$tid][] = $tg;
    }
    $sr = $db->prepare("SELECT tr.task_id, r.id, r.name, r.level FROM task_results tr JOIN results r ON r.id = tr.result_id WHERE tr.task_id IN ($ph)");
    $sr->execute($ids);
    foreach ($sr->fetchAll() as $rs) {
        $tid = (int)$rs['task_id']; unset($rs['task_id']);
        $resultsByTask[$tid][] = $rs;
    }

    $now = routine_now();
    $query = trim((string)($args['query'] ?? ''));
    $terms = $query !== '' ? preg_split('/\s+/u', mb_strtolower($query, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) : [];
    $out = [];
    foreach ($rows as $r) {
        $tid = (int)$r['id'];
        $r['people'] = $peopleByTask[$tid] ?? [];
        $r['tags'] = $tagsByTask[$tid] ?? [];
        $r['results'] = $resultsByTask[$tid] ?? [];
        routine_enrich_task($r, $now);
        if ($terms) {
            $hay = mb_strtolower(implode(' ', array_merge(
                [(string)$r['name'], (string)$r['description'], (string)$r['location'], (string)$r['deadline']],
                array_column($r['people'], 'name'),
                array_column($r['tags'], 'name'),
                array_column($r['results'], 'name')
            )), 'UTF-8');
            $matched = true;
            foreach ($terms as $t) {
                if (!str_contains($hay, $t)) { $matched = false; break; }
            }
            if (!$matched) continue;
        }
        $out[] = $r;
    }
    return $out;
}

function handle_get_task(PDO $db, array $args): array {
    $task = ai_get_task_full($db, current_user_id(), (int)($args['id'] ?? 0), true);
    return $task ?: ['error' => 'Task not found'];
}

function handle_create_task(PDO $db, array $args): array {
    $uid = current_user_id();
    $name = trim((string)($args['name'] ?? ''));
    if ($name === '') return ['error' => '任务名称不能为空'];
    $type = (string)($args['task_type'] ?? 'general');
    if (!task_type_valid($type)) return ['error' => 'Invalid task type'];
    $stage = (string)($args['stage'] ?? 'in_progress');
    if (!in_array($stage, ['in_progress', 'stage_complete', 'completed', 'failed'], true)) return ['error' => 'Invalid stage'];

    $deadline = ai_validate_deadline($args['deadline'] ?? '');
    if ($deadline === null) return ['error' => '截止日期格式无效，请使用 YYYY-MM-DD、"尽快"、"自由" 或留空'];

    $routine = routine_prepare_fields(array_merge($args, ['task_type' => $type, 'stage' => $stage]), null);
    if (!$routine['ok']) return ['error' => $routine['error']];
    $rf = $routine['fields'];

    $stageNum = max(1, (int)($args['stage_number'] ?? 1));
    $imp = validate_int($args['importance'] ?? 3, 3, 1, 5);
    $nec = validate_int($args['necessity'] ?? 3, 3, 1, 5);
    $pri = isset($args['priority']) ? (int)$args['priority'] : 0;
    if ($pri <= 0) {
        $ps = $db->prepare('SELECT COALESCE(MAX(priority), 0) + 1 FROM tasks WHERE archived = 0 AND user_id = ?');
        $ps->execute([$uid]);
        $pri = (int)$ps->fetchColumn();
    }

    $stmt = $db->prepare('INSERT INTO tasks (user_id, name, description, stage, stage_number, priority, importance, necessity, deadline, location, task_type, meeting_auto_from, routine_freq, routine_time, routine_weekdays, routine_month_day, routine_next_due_at, routine_snoozed_until, routine_cleared_log_date, routine_cleared_prev_due) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $uid, $name, trim((string)($args['description'] ?? '')), $stage, $stageNum, $pri, $imp, $nec, $deadline,
        trim((string)($args['location'] ?? '')), $type, $type === 'meeting' ? today() : null,
        $rf['routine_freq'], $rf['routine_time'], $rf['routine_weekdays'], $rf['routine_month_day'],
        $rf['routine_next_due_at'], $rf['routine_snoozed_until'], $rf['routine_cleared_log_date'], $rf['routine_cleared_prev_due'],
    ]);
    $id = (int)$db->lastInsertId();
    if (!empty($args['people_ids']) && is_array($args['people_ids'])) ai_attach_people($db, $uid, $id, $args['people_ids']);
    if (!empty($args['tag_ids']) && is_array($args['tag_ids'])) ai_attach_task_tags($db, $uid, $id, $args['tag_ids']);
    if (!empty($args['result_ids']) && is_array($args['result_ids'])) ai_attach_task_results($db, $uid, $id, $args['result_ids']);
    return ai_get_task_full($db, $uid, $id);
}

function handle_update_task(PDO $db, array $args): array {
    $id = (int)($args['id'] ?? 0);
    $uid = current_user_id();
    $curStmt = $db->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
    $curStmt->execute([$id, $uid]);
    $existing = $curStmt->fetch();
    if (!$existing) return ['error' => 'Task not found'];

    $fields = []; $params = [];
    if (array_key_exists('task_type', $args) && !task_type_valid((string)$args['task_type'])) return ['error' => 'Invalid task type'];
    if (array_key_exists('stage', $args) && !in_array((string)$args['stage'], ['in_progress', 'stage_complete', 'completed', 'failed'], true)) {
        return ['error' => 'Invalid stage'];
    }
    if (array_key_exists('deadline', $args)) {
        $dl = ai_validate_deadline($args['deadline']);
        if ($dl === null) return ['error' => '截止日期格式无效，请使用 YYYY-MM-DD、"尽快"、"自由" 或留空'];
        $args['deadline'] = $dl;
    }
    if (array_key_exists('importance', $args)) $args['importance'] = validate_int($args['importance'], 3, 1, 5);
    if (array_key_exists('necessity', $args)) $args['necessity'] = validate_int($args['necessity'], 3, 1, 5);
    if (array_key_exists('stage_number', $args)) $args['stage_number'] = max(1, (int)$args['stage_number']);
    if (array_key_exists('archived', $args)) $args['archived'] = (int)(bool)$args['archived'];

    foreach (['name', 'description', 'stage', 'stage_number', 'archived', 'priority', 'importance', 'necessity', 'deadline', 'location', 'task_type'] as $f) {
        if (array_key_exists($f, $args)) { $fields[] = "$f = ?"; $params[] = $args[$f]; }
    }
    if (array_key_exists('task_type', $args)) {
        $fields[] = "meeting_auto_from = CASE WHEN ?='meeting' THEN COALESCE(meeting_auto_from,CURDATE()) ELSE NULL END";
        $params[] = $args['task_type'];
    }
    $routineTouched = array_key_exists('task_type', $args)
        || array_key_exists('routine_freq', $args)
        || array_key_exists('routine_time', $args)
        || array_key_exists('routine_weekdays', $args)
        || array_key_exists('routine_month_day', $args)
        || array_key_exists('stage', $args)
        || array_key_exists('archived', $args);
    if ($routineTouched) {
        $routine = routine_prepare_fields($args, $existing);
        if (!$routine['ok']) return ['error' => $routine['error']];
        foreach ($routine['fields'] as $col => $val) { $fields[] = "$col = ?"; $params[] = $val; }
    }
    if ($fields) {
        if (array_key_exists('stage', $args)) $fields[] = 'stage_changed_at = NOW()';
        $params[] = $id; $params[] = $uid;
        $db->prepare('UPDATE tasks SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?')->execute($params);
    }
    if (($args['task_type'] ?? '') === 'meeting') meeting_reopen_task($db, $uid, $id);
    if (isset($args['people_ids']) && is_array($args['people_ids'])) ai_attach_people($db, $uid, $id, $args['people_ids']);
    if (isset($args['tag_ids']) && is_array($args['tag_ids'])) ai_attach_task_tags($db, $uid, $id, $args['tag_ids']);
    if (isset($args['result_ids']) && is_array($args['result_ids'])) ai_attach_task_results($db, $uid, $id, $args['result_ids']);
    return ai_get_task_full($db, $uid, $id);
}

function handle_delete_task(PDO $db, array $args): array {
    $id = (int)($args['id'] ?? 0);
    $uid = current_user_id();
    $task = ai_get_task_full($db, $uid, $id);
    if (!$task) return ['error' => 'Task not found'];
    $selNotes = $db->prepare('SELECT wn.id FROM worklog_notes wn JOIN work_logs wl ON wn.worklog_id = wl.id WHERE wl.task_id = ?');
    $selNotes->execute([$id]);
    delete_attachments($db, 'worklog_note', array_column($selNotes->fetchAll(), 'id'));
    delete_attachments($db, 'task', [$id]);
    $db->prepare('DELETE FROM tasks WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    return ['deleted' => $task];
}

function handle_reorder_tasks(PDO $db, array $args): array {
    $uid = current_user_id();
    $ids = $args['ids'] ?? null;
    $moveTaskId = isset($args['task_id']) ? (int)$args['task_id'] : 0;
    $position = isset($args['position']) ? (int)$args['position'] : 0;

    if ((!is_array($ids) || !$ids) && !($moveTaskId > 0 && $position > 0)) {
        return ['error' => '请提供 ids（任务顺序列表）或 task_id + position'];
    }

    try {
        $db->beginTransaction();
        $st = $db->prepare('SELECT id FROM tasks WHERE user_id = ? AND archived = 0 ORDER BY priority ASC, id ASC FOR UPDATE');
        $st->execute([$uid]);
        $current = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$current) { $db->rollBack(); return ['error' => '没有可重排的活跃任务']; }

        if (is_array($ids) && $ids) {
            $clean = [];
            foreach ($ids as $raw) {
                $v = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($v === false) { $db->rollBack(); return ['error' => '任务 ID 无效']; }
                $clean[] = (int)$v;
            }
            if (count(array_unique($clean)) !== count($clean)) { $db->rollBack(); return ['error' => '任务顺序中有重复项']; }
            $currentSet = array_flip($current);
            foreach ($clean as $cid) {
                if (!isset($currentSet[$cid])) { $db->rollBack(); return ['error' => "任务 #{$cid} 不存在或已归档"]; }
            }
            // Replace only the specified tasks' slots, preserving unlisted tasks' positions.
            $selected = array_flip($clean);
            $idx = 0;
            $newOrder = [];
            foreach ($current as $cid) {
                $newOrder[] = isset($selected[$cid]) ? $clean[$idx++] : $cid;
            }
        } else {
            $curPos = array_search($moveTaskId, $current, true);
            if ($curPos === false) { $db->rollBack(); return ['error' => "任务 #{$moveTaskId} 不存在或已归档"]; }
            $newOrder = $current;
            array_splice($newOrder, $curPos, 1);
            $targetIdx = max(0, min(count($newOrder), $position - 1));
            array_splice($newOrder, $targetIdx, 0, [$moveTaskId]);
        }

        $upd = $db->prepare('UPDATE tasks SET priority = ? WHERE id = ? AND user_id = ? AND archived = 0');
        foreach ($newOrder as $i => $tid) $upd->execute([$i + 1, $tid, $uid]);
        $db->commit();
        return ['updated' => true, 'ids' => $newOrder, '_notice' => '🔢 已更新任务优先级排序'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['error' => $e->getMessage()];
    }
}

function handle_snooze_routine_task(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $days = (int)($args['days'] ?? 0);
    $hours = (int)($args['hours'] ?? 0);
    $res = routine_snooze_task($db, $uid, $id, $days, $hours);
    if (!$res['ok']) return ['error' => $res['error']];
    $task = ai_get_task_full($db, $uid, $id);
    return ['snoozed' => true, 'snoozed_until' => $res['snoozed_until'], 'task' => $task,
            '_notice' => '⏰ 已延期常规任务至 ' . substr($res['snoozed_until'], 5, 11)];
}

function handle_ignore_routine_task(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $res = routine_ignore_task($db, $uid, $id);
    if (!$res['ok']) return ['error' => $res['error']];
    $task = ai_get_task_full($db, $uid, $id);
    return ['ignored' => true, 'next_due_at' => $res['next_due_at'], 'task' => $task,
            '_notice' => '⏭️ 已忽略本次常规提醒'];
}

function handle_match_task_mails(PDO $db, array $args): array {
    if (!class_exists('TaskMailMatcher')) return ['error' => '邮件匹配功能不可用'];
    $uid = current_user_id();
    $taskId = (int)($args['task_id'] ?? 0);
    @set_time_limit(110);
    try {
        $res = (new TaskMailMatcher($db, $uid))->run($taskId, 50);
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    $res['items'] = ai_task_related_mails($db, $uid, $taskId);
    $res['_notice'] = "🔗 已比对 {$res['checked']} 封邮件，新匹配 {$res['matched']} 封";
    return $res;
}

function handle_link_task_mail(PDO $db, array $args): array {
    $uid = current_user_id();
    $taskId = (int)($args['task_id'] ?? 0);
    $mid = (int)($args['message_id'] ?? 0);
    $status = (string)($args['status'] ?? 'confirmed');
    $reason = mb_substr(trim((string)($args['reason'] ?? '手动关联')), 0, 300, 'UTF-8');
    if (!in_array($status, ['confirmed', 'rejected', 'ai'], true)) return ['error' => 'status 无效'];
    $chkT = $db->prepare('SELECT 1 FROM tasks WHERE id = ? AND user_id = ?');
    $chkT->execute([$taskId, $uid]);
    if (!$chkT->fetchColumn()) return ['error' => '任务不存在'];
    $chkM = $db->prepare('SELECT 1 FROM mail_messages WHERE id = ? AND user_id = ?');
    $chkM->execute([$mid, $uid]);
    if (!$chkM->fetchColumn()) return ['error' => '邮件不存在'];
    $score = $status === 'confirmed' ? 100 : 0;
    $db->prepare('INSERT INTO task_mail_links (user_id, task_id, message_id, score, reason, status) VALUES (?, ?, ?, ?, ?, ?)
                  ON DUPLICATE KEY UPDATE status = VALUES(status), score = IF(VALUES(status)="confirmed", 100, score), reason = IF(? <> "", ?, reason)')
       ->execute([$uid, $taskId, $mid, $score, $reason !== '' ? $reason : '手动关联', $status, $reason, $reason]);
    return ['ok' => true, 'task_id' => $taskId, 'message_id' => $mid, 'status' => $status,
            'items' => ai_task_related_mails($db, $uid, $taskId)];
}

// ===== PLAN HANDLERS =====

function handle_list_plans(PDO $db, array $args): array {
    $uid = current_user_id();
    $where = ['t.user_id = ?'];
    $params = [$uid];
    if (!empty($args['task_id'])) { $where[] = 'p.task_id = ?'; $params[] = (int)$args['task_id']; }
    if (!empty($args['date'])) {
        if (!validate_date((string)$args['date'])) return ['error' => 'Invalid date'];
        $where[] = 'p.planned_date = ?'; $params[] = $args['date'];
    } else {
        if (!empty($args['date_from'])) {
            if (!validate_date((string)$args['date_from'])) return ['error' => 'Invalid date_from'];
            $where[] = 'p.planned_date >= ?'; $params[] = $args['date_from'];
        }
        if (!empty($args['date_to'])) {
            if (!validate_date((string)$args['date_to'])) return ['error' => 'Invalid date_to'];
            $where[] = 'p.planned_date <= ?'; $params[] = $args['date_to'];
        }
    }
    if (array_key_exists('include_completed', $args) && !$args['include_completed']) {
        $where[] = 'p.is_completed = 0';
    }
    $sql = 'SELECT p.*, t.name AS task_name, t.task_type, t.stage, t.archived
            FROM plans p JOIN tasks t ON p.task_id = t.id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY p.planned_date ASC, p.plan_time ASC, p.id ASC LIMIT 100';
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function handle_add_plan(PDO $db, array $args): array {
    $pt = trim((string)($args['plan_time'] ?? ''));
    $pet = trim((string)($args['plan_end_time'] ?? ''));
    if (!validate_date((string)($args['planned_date'] ?? ''))) return ['error' => 'Invalid planned date'];
    if (!ai_validate_hhmm($pt) || !ai_validate_hhmm($pet)) return ['error' => '时间格式应为 HH:MM'];
    $plan = add_task_plan($db, current_user_id(), [
        'task_id' => (int)($args['task_id'] ?? 0),
        'planned_date' => $args['planned_date'],
        'plan_time' => $pt,
        'plan_end_time' => $pet,
    ]);
    return $plan ?: ['error' => 'Task not found'];
}

function handle_update_plan(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT p.*, t.task_type FROM plans p JOIN tasks t ON p.task_id = t.id WHERE p.id = ? AND t.user_id = ?');
    $st->execute([$id, $uid]);
    $existing = $st->fetch();
    if (!$existing) return ['error' => 'Plan not found'];

    $fields = []; $params = [];
    if (array_key_exists('planned_date', $args)) {
        $d = trim((string)$args['planned_date']);
        if (!validate_date($d)) return ['error' => 'Invalid planned_date'];
        $fields[] = 'planned_date = ?'; $params[] = $d;
    }
    if (array_key_exists('plan_time', $args)) {
        $pt = trim((string)$args['plan_time']);
        if (!ai_validate_hhmm($pt)) return ['error' => 'plan_time 格式应为 HH:MM 或空字符串'];
        $fields[] = 'plan_time = ?'; $params[] = $pt;
    }
    if (array_key_exists('plan_end_time', $args)) {
        $pet = trim((string)$args['plan_end_time']);
        if (!ai_validate_hhmm($pet)) return ['error' => 'plan_end_time 格式应为 HH:MM 或空字符串'];
        $fields[] = 'plan_end_time = ?'; $params[] = $pet;
    }
    if ($fields) {
        $params[] = $id;
        $db->prepare('UPDATE plans SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        if ($existing['task_type'] === 'meeting' && !(int)$existing['is_completed']) {
            meeting_reopen_task($db, $uid, (int)$existing['task_id']);
        }
    }
    $out = $db->prepare('SELECT * FROM plans WHERE id = ?');
    $out->execute([$id]);
    return $out->fetch();
}

function handle_complete_plan(PDO $db, array $args): array {
    $plan = complete_plan($db, current_user_id(), (int)($args['id'] ?? 0));
    if (!$plan) return ['error' => 'Plan not found'];
    $plan['_notice'] = '✅ 已完成计划并同步工作量';
    return $plan;
}

function handle_delete_plan(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT p.*, t.name AS task_name FROM plans p JOIN tasks t ON p.task_id = t.id WHERE p.id = ? AND t.user_id = ?');
    $st->execute([$id, $uid]);
    $existing = $st->fetch();
    if (!$existing) return ['error' => 'Plan not found'];
    $db->prepare('DELETE FROM plans WHERE id = ?')->execute([$id]);
    return ['deleted' => true, 'plan' => $existing];
}

// ===== WORK LOG & NOTE HANDLERS =====

function handle_toggle_worklog(PDO $db, array $args): array {
    $uid = current_user_id();
    $task_id = (int)($args['task_id'] ?? 0);
    $date = trim((string)($args['date'] ?? today()));
    if (!validate_date($date)) return ['error' => 'Invalid date format (YYYY-MM-DD)'];
    $chk = $db->prepare('SELECT 1 FROM tasks WHERE id = ? AND user_id = ?');
    $chk->execute([$task_id, $uid]);
    if (!$chk->fetchColumn()) return ['error' => 'Task not found'];

    $stmt = $db->prepare('SELECT id FROM work_logs WHERE task_id = ? AND log_date = ?');
    $stmt->execute([$task_id, $date]);
    $existing = $stmt->fetch();
    if ($existing) {
        ai_purge_worklog_note_attachments($db, [(int)$existing['id']]);
        $db->prepare('DELETE FROM work_logs WHERE id = ?')->execute([$existing['id']]);
        $restored = routine_on_worklog_removed($db, $uid, $task_id, $date);
        return ['action' => 'removed', 'task_id' => $task_id, 'date' => $date, 'routine_restored' => $restored];
    }
    $db->prepare('INSERT INTO work_logs (task_id, log_date) VALUES (?, ?)')->execute([$task_id, $date]);
    $newId = (int)$db->lastInsertId();
    $cleared = routine_on_worklog_added($db, $uid, $task_id, $date);
    return ['action' => 'added', 'id' => $newId, 'task_id' => $task_id, 'date' => $date, 'routine_cleared' => $cleared];
}

function handle_get_worklogs_by_date(PDO $db, array $args): array {
    $date = (string)($args['date'] ?? today());
    $stmt = $db->prepare('SELECT wl.*, t.name AS task_name,
        (SELECT content FROM worklog_notes WHERE worklog_id = wl.id ORDER BY created_at DESC LIMIT 1) AS latest_note
        FROM work_logs wl JOIN tasks t ON wl.task_id = t.id WHERE wl.log_date = ? AND t.user_id = ?');
    $stmt->execute([$date, current_user_id()]);
    return $stmt->fetchAll();
}

function handle_get_worklogs_by_task(PDO $db, array $args): array {
    $uid = current_user_id();
    $taskId = (int)($args['task_id'] ?? 0);
    $limit = max(1, min(200, (int)($args['limit'] ?? 60)));
    $chk = $db->prepare('SELECT 1 FROM tasks WHERE id = ? AND user_id = ?');
    $chk->execute([$taskId, $uid]);
    if (!$chk->fetchColumn()) return ['error' => 'Task not found'];
    $st = $db->prepare("SELECT wl.*, (SELECT COUNT(*) FROM worklog_notes wn WHERE wn.worklog_id = wl.id) AS note_count
                        FROM work_logs wl WHERE wl.task_id = ? ORDER BY wl.log_date DESC LIMIT $limit");
    $st->execute([$taskId]);
    return $st->fetchAll();
}

function handle_update_worklog_duration(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $chk = $db->prepare('SELECT 1 FROM work_logs wl JOIN tasks t ON wl.task_id = t.id WHERE wl.id = ? AND t.user_id = ?');
    $chk->execute([$id, $uid]);
    if (!$chk->fetchColumn()) return ['error' => 'Worklog not found'];
    $dur = trim((string)($args['duration'] ?? ''));
    $db->prepare('UPDATE work_logs SET duration = ? WHERE id = ?')->execute([$dur, $id]);
    return ['updated' => true, 'id' => $id, 'duration' => $dur];
}

function handle_get_worklog_notes(PDO $db, array $args): array {
    $uid = current_user_id();
    $worklogId = (int)($args['worklog_id'] ?? 0);
    $taskId = (int)($args['task_id'] ?? 0);
    if ($taskId > 0) {
        $stmt = $db->prepare('SELECT wn.*, wl.log_date, wl.task_id FROM worklog_notes wn
            JOIN work_logs wl ON wn.worklog_id = wl.id
            JOIN tasks t ON wl.task_id = t.id
            WHERE wl.task_id = ? AND t.user_id = ? ORDER BY wl.log_date DESC, wn.created_at DESC LIMIT 100');
        $stmt->execute([$taskId, $uid]);
        return $stmt->fetchAll();
    }
    if ($worklogId > 0) {
        $stmt = $db->prepare('SELECT wn.* FROM worklog_notes wn
            JOIN work_logs wl ON wn.worklog_id = wl.id
            JOIN tasks t ON wl.task_id = t.id
            WHERE wn.worklog_id = ? AND t.user_id = ? ORDER BY wn.created_at ASC');
        $stmt->execute([$worklogId, $uid]);
        return $stmt->fetchAll();
    }
    return ['error' => 'worklog_id or task_id required'];
}

function handle_add_worklog_note(PDO $db, array $args): array {
    $uid = current_user_id();
    $content = trim((string)($args['content'] ?? ''));
    if ($content === '') return ['error' => '备注内容不能为空'];
    $wlId = (int)($args['worklog_id'] ?? 0);
    if (!$wlId && !empty($args['task_id'])) {
        $date = trim((string)($args['date'] ?? today()));
        if (!validate_date($date)) return ['error' => 'Invalid date'];
        $find = $db->prepare('SELECT wl.id FROM work_logs wl JOIN tasks t ON wl.task_id = t.id WHERE wl.task_id = ? AND wl.log_date = ? AND t.user_id = ?');
        $find->execute([(int)$args['task_id'], $date, $uid]);
        $wlId = (int)($find->fetchColumn() ?: 0);
        if (!$wlId) return ['error' => "该任务在 {$date} 尚未记录工作量(+1)，请先调用 toggle_worklog 记录当日工作量后再添加备注"];
    }
    $chk = $db->prepare('SELECT 1 FROM work_logs wl JOIN tasks t ON wl.task_id = t.id WHERE wl.id = ? AND t.user_id = ?');
    $chk->execute([$wlId, $uid]);
    if (!$chk->fetchColumn()) return ['error' => 'Worklog not found'];
    $stmt = $db->prepare('INSERT INTO worklog_notes (worklog_id, content) VALUES (?, ?)');
    $stmt->execute([$wlId, $content]);
    return ['id' => (int)$db->lastInsertId(), 'worklog_id' => $wlId, 'content' => $content];
}

function handle_delete_worklog_note(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $chk = $db->prepare('SELECT wn.id, wn.content FROM worklog_notes wn JOIN work_logs wl ON wn.worklog_id = wl.id JOIN tasks t ON wl.task_id = t.id WHERE wn.id = ? AND t.user_id = ?');
    $chk->execute([$id, $uid]);
    $row = $chk->fetch();
    if (!$row) return ['error' => 'Note not found'];
    delete_attachments($db, 'worklog_note', [$id]);
    $db->prepare('DELETE FROM worklog_notes WHERE id = ?')->execute([$id]);
    return ['deleted' => true, 'id' => $id];
}

// ===== WORK DIARY HANDLERS =====

function ai_diary_normalize_content($raw): ?string {
    if (!is_string($raw)) return null;
    $text = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if ($text === '' || preg_match('/^\s*$/u', $text)) return null;
    if (str_contains($text, "\0") || mb_strlen($text, 'UTF-8') > 10000) return null;
    return $text;
}

function handle_list_diary_entries(PDO $db, array $args): array {
    $uid = current_user_id();
    $where = ['user_id = ?'];
    $params = [$uid];
    $limit = max(1, min(100, (int)($args['limit'] ?? 50)));
    $hasFilter = !empty($args['date']) || !empty($args['date_from']) || !empty($args['date_to']) || !empty($args['query']);
    if (!empty($args['date'])) {
        if (!validate_date((string)$args['date'])) return ['error' => 'Invalid date'];
        $where[] = 'entry_date = ?'; $params[] = $args['date'];
    } elseif (!$hasFilter) {
        $where[] = 'entry_date = ?'; $params[] = today();
    } else {
        if (!empty($args['date_from'])) {
            if (!validate_date((string)$args['date_from'])) return ['error' => 'Invalid date_from'];
            $where[] = 'entry_date >= ?'; $params[] = $args['date_from'];
        }
        if (!empty($args['date_to'])) {
            if (!validate_date((string)$args['date_to'])) return ['error' => 'Invalid date_to'];
            $where[] = 'entry_date <= ?'; $params[] = $args['date_to'];
        }
    }
    if (!empty($args['query'])) {
        $q = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim((string)$args['query'])) . '%';
        $where[] = "content LIKE ? ESCAPE '!'"; $params[] = $q;
    }
    $order = (!empty($args['date']) || !$hasFilter) ? 'id ASC' : 'entry_date DESC, id DESC';
    $st = $db->prepare("SELECT id, entry_date, content, version, created_at, updated_at FROM work_diary_entries WHERE " . implode(' AND ', $where) . " ORDER BY $order LIMIT $limit");
    $st->execute($params);
    $items = $st->fetchAll();
    foreach ($items as &$it) { $it['id'] = (int)$it['id']; $it['version'] = (int)$it['version']; }
    unset($it);
    return ['total' => count($items), 'items' => $items];
}

function handle_add_diary_entry(PDO $db, array $args): array {
    $uid = current_user_id();
    $date = trim((string)($args['entry_date'] ?? today()));
    if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $date) || !validate_date($date)) return ['error' => '请选择有效日期 (YYYY-MM-DD)'];
    $content = ai_diary_normalize_content($args['content'] ?? null);
    if ($content === null) return ['error' => '日记内容不能为空且不超过 10000 字'];
    $token = 'ai-' . bin2hex(random_bytes(16));
    $st = $db->prepare('INSERT INTO work_diary_entries (user_id, entry_date, content, client_token) VALUES (?, ?, ?, ?)');
    $st->execute([$uid, $date, $content, $token]);
    $id = (int)$db->lastInsertId();
    $sel = $db->prepare('SELECT id, entry_date, content, version, created_at, updated_at FROM work_diary_entries WHERE id = ?');
    $sel->execute([$id]);
    $row = $sel->fetch();
    $row['id'] = (int)$row['id']; $row['version'] = (int)$row['version'];
    $row['_notice'] = "✍️ 已记录 {$date} 工作日记";
    return $row;
}

function handle_update_diary_entry(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $content = ai_diary_normalize_content($args['content'] ?? null);
    if ($content === null) return ['error' => '日记内容不能为空且不超过 10000 字'];
    $st = $db->prepare('UPDATE work_diary_entries SET content = ?, version = version + 1 WHERE id = ? AND user_id = ?');
    $st->execute([$content, $id, $uid]);
    if (!$st->rowCount()) return ['error' => '日记不存在'];
    $sel = $db->prepare('SELECT id, entry_date, content, version, created_at, updated_at FROM work_diary_entries WHERE id = ? AND user_id = ?');
    $sel->execute([$id, $uid]);
    $row = $sel->fetch();
    $row['id'] = (int)$row['id']; $row['version'] = (int)$row['version'];
    $row['_notice'] = '✍️ 已更新工作日记';
    return $row;
}

function handle_delete_diary_entry(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('DELETE FROM work_diary_entries WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    if (!$st->rowCount()) return ['error' => '日记不存在'];
    return ['deleted' => true, 'id' => $id, '_notice' => '🗑️ 已删除工作日记'];
}

// ===== PEOPLE & RELATIONSHIPS HANDLERS =====

function handle_list_people(PDO $db, array $args): array {
    $archived = isset($args['archived']) ? (int)$args['archived'] : 0;
    $stmt = $db->prepare('SELECT id, name, relationship, bio, importance, usefulness, closeness, is_me, archived FROM people WHERE archived = ? AND user_id = ? ORDER BY importance DESC, name ASC');
    $stmt->execute([$archived, current_user_id()]);
    return $stmt->fetchAll();
}

function handle_get_person(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $stmt = $db->prepare('SELECT * FROM people WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $uid]);
    $person = $stmt->fetch();
    if (!$person) return ['error' => 'Person not found'];
    $st = $db->prepare('SELECT t.id, t.name, t.stage, t.deadline, t.archived FROM tasks t JOIN task_people tp ON t.id = tp.task_id WHERE tp.people_id = ? AND t.user_id = ? ORDER BY t.archived ASC, t.updated_at DESC LIMIT 50');
    $st->execute([$id, $uid]);
    $person['tasks'] = $st->fetchAll();
    return $person;
}

function handle_create_person(PDO $db, array $args): array {
    $name = trim((string)($args['name'] ?? ''));
    if ($name === '') return ['error' => '姓名不能为空'];
    $stmt = $db->prepare('INSERT INTO people (user_id, name, relationship, bio, importance, usefulness, closeness) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        current_user_id(), $name,
        trim((string)($args['relationship'] ?? '')),
        trim((string)($args['bio'] ?? '')),
        validate_int($args['importance'] ?? 0, 0, 0, 5),
        validate_int($args['usefulness'] ?? 0, 0, 0, 5),
        validate_int($args['closeness'] ?? 0, 0, 0, 5),
    ]);
    $stmt = $db->prepare('SELECT * FROM people WHERE id = ?');
    $stmt->execute([(int)$db->lastInsertId()]);
    return $stmt->fetch();
}

function handle_update_person(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $chk = $db->prepare('SELECT is_me FROM people WHERE id = ? AND user_id = ?');
    $chk->execute([$id, $uid]);
    $existing = $chk->fetch();
    if (!$existing) return ['error' => 'Person not found'];
    if ($existing['is_me'] && !empty($args['archived'])) return ['error' => '不能归档“我”本人记录'];

    $fields = []; $params = [];
    foreach (['name', 'relationship', 'bio', 'importance', 'usefulness', 'closeness', 'archived'] as $f) {
        if (!array_key_exists($f, $args)) continue;
        $fields[] = "$f = ?";
        if (in_array($f, ['importance', 'usefulness', 'closeness'], true)) $params[] = validate_int($args[$f], 0, 0, 5);
        elseif ($f === 'archived') $params[] = (int)(bool)$args[$f];
        else $params[] = trim((string)$args[$f]);
    }
    if ($fields) {
        $params[] = $id; $params[] = $uid;
        $db->prepare('UPDATE people SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?')->execute($params);
    }
    $stmt = $db->prepare('SELECT * FROM people WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $uid]);
    return $stmt->fetch();
}

function handle_delete_person(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $chk = $db->prepare('SELECT id, name, is_me FROM people WHERE id = ? AND user_id = ?');
    $chk->execute([$id, $uid]);
    $person = $chk->fetch();
    if (!$person) return ['error' => 'Person not found'];
    if ($person['is_me']) return ['error' => '不能删除“我”本人记录'];
    $db->prepare('DELETE FROM people WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    return ['deleted' => true, 'person' => $person];
}

function handle_get_relationships(PDO $db, array $args): array {
    $uid = current_user_id();
    $stmt = $db->prepare('SELECT * FROM people WHERE archived = 0 AND is_me = 0 AND user_id = ? ORDER BY name');
    $stmt->execute([$uid]);
    $people = $stmt->fetchAll();

    $stmt = $db->prepare('SELECT * FROM people WHERE is_me = 1 AND user_id = ? LIMIT 1');
    $stmt->execute([$uid]);
    $me = $stmt->fetch();

    $stmt = $db->prepare('SELECT tp.people_id, COUNT(wl.id) AS cnt FROM task_people tp JOIN tasks t ON t.id = tp.task_id JOIN work_logs wl ON wl.task_id = t.id WHERE t.user_id = ? GROUP BY tp.people_id');
    $stmt->execute([$uid]);
    $workloads = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $stmt = $db->prepare('SELECT tp.people_id, COUNT(rl.id) AS cnt FROM task_people tp JOIN tasks t ON t.id = tp.task_id JOIN result_logs rl ON rl.task_id = t.id WHERE t.user_id = ? GROUP BY tp.people_id');
    $stmt->execute([$uid]);
    $resultCounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $meName = $me ? $me['name'] : '我';
    $nodes = [[
        'id' => 0, 'name' => '我', 'subtitle' => ($meName && $meName !== '我') ? $meName : '',
        'type' => 'me', 'workload' => 0, 'results' => 0,
    ]];
    $edges = [];
    foreach ($people as $person) {
        $workload = (int)($workloads[$person['id']] ?? 0);
        $result_count = (int)($resultCounts[$person['id']] ?? 0);
        $nodes[] = [
            'id' => (int)$person['id'], 'name' => $person['name'], 'type' => 'person',
            'relationship' => $person['relationship'],
            'importance' => (int)$person['importance'], 'usefulness' => (int)$person['usefulness'], 'closeness' => (int)$person['closeness'],
            'workload' => $workload, 'results' => $result_count,
        ];
        if ($workload > 0 || $result_count > 0) {
            $edges[] = ['source' => 0, 'target' => (int)$person['id'], 'workload' => $workload, 'results' => $result_count];
        }
    }
    usort($nodes, function ($a, $b) {
        if ($a['type'] === 'me') return -1;
        if ($b['type'] === 'me') return 1;
        return $b['workload'] <=> $a['workload'];
    });
    return ['nodes' => $nodes, 'edges' => $edges];
}

// ===== TAG HANDLERS =====

function handle_list_tags(PDO $db, array $args): array {
    $archived = isset($args['archived']) ? (int)$args['archived'] : 0;
    $stmt = $db->prepare('SELECT id, name, color, archived FROM tags WHERE archived = ? AND user_id = ? ORDER BY name ASC');
    $stmt->execute([$archived, current_user_id()]);
    return $stmt->fetchAll();
}

function handle_create_tag(PDO $db, array $args): array {
    $name = trim((string)($args['name'] ?? ''));
    if ($name === '') return ['error' => '标签名不能为空'];
    $stmt = $db->prepare('INSERT INTO tags (user_id, name, color) VALUES (?, ?, ?)');
    $stmt->execute([current_user_id(), $name, trim((string)($args['color'] ?? '#3B82F6')) ?: '#3B82F6']);
    $stmt = $db->prepare('SELECT * FROM tags WHERE id = ?');
    $stmt->execute([(int)$db->lastInsertId()]);
    return $stmt->fetch();
}

function handle_update_tag(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $chk = $db->prepare('SELECT 1 FROM tags WHERE id = ? AND user_id = ?');
    $chk->execute([$id, $uid]);
    if (!$chk->fetchColumn()) return ['error' => 'Tag not found'];
    $fields = []; $params = [];
    foreach (['name', 'color', 'archived'] as $f) {
        if (array_key_exists($f, $args)) {
            $fields[] = "$f = ?";
            $params[] = $f === 'archived' ? (int)(bool)$args[$f] : trim((string)$args[$f]);
        }
    }
    if ($fields) {
        $params[] = $id; $params[] = $uid;
        $db->prepare('UPDATE tags SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?')->execute($params);
    }
    $stmt = $db->prepare('SELECT * FROM tags WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $uid]);
    return $stmt->fetch();
}

function handle_delete_tag(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('DELETE FROM tags WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    if (!$st->rowCount()) return ['error' => 'Tag not found'];
    return ['deleted' => true, 'id' => $id];
}

// ===== RESULT & RESULT LOG HANDLERS =====

function handle_list_results(PDO $db, array $args): array {
    $uid = current_user_id();
    $archived = isset($args['archived']) ? (int)$args['archived'] : 0;
    $stmt = $db->prepare('SELECT id, name, quantity, level, archived FROM results WHERE archived = ? AND user_id = ? ORDER BY created_at DESC, name ASC');
    $stmt->execute([$archived, $uid]);
    $rows = $stmt->fetchAll();
    if (!$rows) return [];
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT rt.result_id, t.id, t.name, t.color FROM result_tags rt JOIN tags t ON t.id = rt.tag_id WHERE rt.result_id IN ($ph)");
    $st->execute($ids);
    $byRes = [];
    foreach ($st->fetchAll() as $tg) { $rid = (int)$tg['result_id']; unset($tg['result_id']); $byRes[$rid][] = $tg; }
    foreach ($rows as &$r) $r['tags'] = $byRes[(int)$r['id']] ?? [];
    unset($r);
    return $rows;
}

function handle_get_result(PDO $db, array $args): array {
    $res = ai_get_result_full($db, current_user_id(), (int)($args['id'] ?? 0), true);
    return $res ?: ['error' => 'Result not found'];
}

function handle_create_result(PDO $db, array $args): array {
    $uid = current_user_id();
    $name = trim((string)($args['name'] ?? ''));
    if ($name === '') return ['error' => '成果名称不能为空'];
    $qty = max(1, (int)($args['quantity'] ?? 1));
    $level = trim((string)($args['level'] ?? ''));
    $db->prepare('INSERT INTO results (user_id, name, quantity, level) VALUES (?, ?, ?, ?)')->execute([$uid, $name, $qty, $level]);
    $id = (int)$db->lastInsertId();
    if (!empty($args['tag_ids']) && is_array($args['tag_ids'])) ai_attach_result_tags($db, $uid, $id, $args['tag_ids']);
    return ai_get_result_full($db, $uid, $id);
}

function handle_update_result(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $chk = $db->prepare('SELECT 1 FROM results WHERE id = ? AND user_id = ?');
    $chk->execute([$id, $uid]);
    if (!$chk->fetchColumn()) return ['error' => 'Result not found'];
    $fields = []; $params = [];
    foreach (['name', 'quantity', 'level', 'archived'] as $f) {
        if (!array_key_exists($f, $args)) continue;
        $fields[] = "$f = ?";
        if ($f === 'quantity') $params[] = max(1, (int)$args[$f]);
        elseif ($f === 'archived') $params[] = (int)(bool)$args[$f];
        else $params[] = trim((string)$args[$f]);
    }
    if ($fields) {
        $params[] = $id; $params[] = $uid;
        $db->prepare('UPDATE results SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?')->execute($params);
    }
    if (isset($args['tag_ids']) && is_array($args['tag_ids'])) ai_attach_result_tags($db, $uid, $id, $args['tag_ids']);
    return ai_get_result_full($db, $uid, $id);
}

function handle_delete_result(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $res = ai_get_result_full($db, $uid, $id);
    if (!$res) return ['error' => 'Result not found'];
    delete_attachments($db, 'result', [$id]);
    $db->prepare('DELETE FROM results WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    return ['deleted' => true, 'result' => $res];
}

function handle_list_result_logs(PDO $db, array $args): array {
    $uid = current_user_id();
    $where = ['t.user_id = ?']; $params = [$uid];
    if (!empty($args['task_id'])) { $where[] = 'rl.task_id = ?'; $params[] = (int)$args['task_id']; }
    if (!empty($args['date'])) {
        if (!validate_date((string)$args['date'])) return ['error' => 'Invalid date'];
        $where[] = 'rl.log_date = ?'; $params[] = $args['date'];
    } else {
        if (!empty($args['date_from'])) {
            if (!validate_date((string)$args['date_from'])) return ['error' => 'Invalid date_from'];
            $where[] = 'rl.log_date >= ?'; $params[] = $args['date_from'];
        }
        if (!empty($args['date_to'])) {
            if (!validate_date((string)$args['date_to'])) return ['error' => 'Invalid date_to'];
            $where[] = 'rl.log_date <= ?'; $params[] = $args['date_to'];
        }
    }
    $st = $db->prepare('SELECT rl.*, t.name AS task_name, r.name AS result_name, r.level
                        FROM result_logs rl JOIN tasks t ON rl.task_id = t.id JOIN results r ON rl.result_id = r.id
                        WHERE ' . implode(' AND ', $where) . ' ORDER BY rl.log_date DESC, rl.id DESC LIMIT 100');
    $st->execute($params);
    return $st->fetchAll();
}

function handle_add_result_log(PDO $db, array $args): array {
    $uid = current_user_id();
    $taskId = (int)($args['task_id'] ?? 0);
    $resultId = (int)($args['result_id'] ?? 0);
    $date = trim((string)($args['date'] ?? today()));
    if (!validate_date($date)) return ['error' => 'Invalid date format (YYYY-MM-DD)'];

    $chkT = $db->prepare('SELECT 1 FROM tasks WHERE id = ? AND user_id = ?');
    $chkT->execute([$taskId, $uid]);
    if (!$chkT->fetchColumn()) return ['error' => 'Task not found'];
    $chkR = $db->prepare('SELECT 1 FROM results WHERE id = ? AND user_id = ?');
    $chkR->execute([$resultId, $uid]);
    if (!$chkR->fetchColumn()) return ['error' => 'Result not found'];

    $stmt = $db->prepare('INSERT INTO result_logs (task_id, result_id, log_date) VALUES (?, ?, ?)');
    $stmt->execute([$taskId, $resultId, $date]);
    $newId = (int)$db->lastInsertId();

    $chkLink = $db->prepare('SELECT 1 FROM task_results WHERE task_id = ? AND result_id = ?');
    $chkLink->execute([$taskId, $resultId]);
    if (!$chkLink->fetchColumn()) {
        $db->prepare('INSERT INTO task_results (task_id, result_id) VALUES (?, ?)')->execute([$taskId, $resultId]);
    }
    return ['id' => $newId, 'task_id' => $taskId, 'result_id' => $resultId, 'date' => $date];
}

function handle_delete_result_log(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('DELETE rl FROM result_logs rl JOIN tasks t ON rl.task_id = t.id WHERE rl.id = ? AND t.user_id = ?');
    $st->execute([$id, $uid]);
    if (!$st->rowCount()) return ['error' => 'Result log not found'];
    return ['deleted' => true, 'id' => $id];
}

// ===== STATS HANDLERS =====

function handle_get_workload_stats(PDO $db, array $args): array {
    $period = (string)($args['period'] ?? 'all');
    $ref_date = (string)($args['ref_date'] ?? today());
    [$start, $end] = ai_period_bounds($period, $ref_date);
    $sql = 'SELECT t.id, t.name, t.color, COUNT(wl.id) AS total_workload FROM tags t JOIN task_tags tt ON t.id = tt.tag_id JOIN work_logs wl ON tt.task_id = wl.task_id WHERE t.archived = 0 AND t.user_id = ?';
    $params = [current_user_id()];
    if ($start) {
        $sql .= ' AND wl.log_date >= ?'; $params[] = $start;
        if (!empty($args['bounded']) && $end) { $sql .= ' AND wl.log_date <= ?'; $params[] = $end; }
    }
    $sql .= ' GROUP BY t.id, t.name, t.color ORDER BY total_workload DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function handle_get_results_stats(PDO $db, array $args): array {
    $period = (string)($args['period'] ?? 'all');
    $ref_date = (string)($args['ref_date'] ?? today());
    [$start, $end] = ai_period_bounds($period, $ref_date);
    $sql = 'SELECT t.id, t.name, t.color, COUNT(rl.id) AS total_results FROM tags t JOIN task_tags tt ON t.id = tt.tag_id JOIN result_logs rl ON tt.task_id = rl.task_id WHERE t.archived = 0 AND t.user_id = ?';
    $params = [current_user_id()];
    if ($start) {
        $sql .= ' AND rl.log_date >= ?'; $params[] = $start;
        if (!empty($args['bounded']) && $end) { $sql .= ' AND rl.log_date <= ?'; $params[] = $end; }
    }
    $sql .= ' GROUP BY t.id, t.name, t.color ORDER BY total_results DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function handle_get_workload_detail(PDO $db, array $args): array {
    $tagId = (int)($args['tag_id'] ?? 0);
    if (!$tagId) return ['error' => 'tag_id required'];
    [$start] = ai_period_bounds((string)($args['period'] ?? 'all'), (string)($args['ref_date'] ?? today()));
    return ['tag_id' => $tagId, 'tasks' => activity_workload_detail($db, current_user_id(), $tagId, $start)];
}

function handle_get_results_detail(PDO $db, array $args): array {
    $tagId = (int)($args['tag_id'] ?? 0);
    if (!$tagId) return ['error' => 'tag_id required'];
    [$start] = ai_period_bounds((string)($args['period'] ?? 'all'), (string)($args['ref_date'] ?? today()));
    $sql = 'SELECT r.id, r.name, r.level, r.quantity, t.name AS task_name, rl.log_date, rl.id AS log_id
            FROM result_logs rl JOIN results r ON rl.result_id = r.id JOIN tasks t ON rl.task_id = t.id JOIN task_tags tt ON t.id = tt.task_id
            WHERE tt.tag_id = ? AND t.user_id = ?';
    $params = [$tagId, current_user_id()];
    if ($start) { $sql .= ' AND rl.log_date >= ?'; $params[] = $start; }
    $sql .= ' ORDER BY r.level ASC, r.name ASC';
    $st = $db->prepare($sql);
    $st->execute($params);
    return ['tag_id' => $tagId, 'results' => $st->fetchAll()];
}

function handle_get_calendar_data(PDO $db, array $args): array {
    $month = (string)($args['month'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) return ['error' => 'month 格式应为 YYYY-MM'];
    $start = $month . '-01';
    $end = date('Y-m-t', strtotime($start));
    return activity_calendar_events($db, current_user_id(), $start, $end);
}

function handle_get_daily_status(PDO $db, array $args): array {
    $uid = current_user_id();
    $date = (string)($args['date'] ?? today());
    if (!validate_date($date)) return ['error' => 'Invalid date'];
    $data = activity_daily_records($db, $uid, $date);
    unset($data['date']);
    try {
        $st = $db->prepare('SELECT id, entry_date, content, version, created_at, updated_at FROM work_diary_entries WHERE user_id = ? AND entry_date = ? ORDER BY id ASC');
        $st->execute([$uid, $date]);
        $data['diary_entries'] = $st->fetchAll();
    } catch (Throwable $e) {
        $data['diary_entries'] = [];
    }
    return $data;
}

// ===== REPORT HANDLERS =====

function handle_list_reports(PDO $db, array $args): array {
    $uid = current_user_id();
    $sql = 'SELECT id, period_type, period_key, period_start, period_end, title, model, created_at, updated_at FROM reports WHERE user_id = ?';
    $params = [$uid];
    if (!empty($args['period_type'])) {
        if (!in_array($args['period_type'], ['daily', 'weekly', 'monthly', 'yearly'], true)) return ['error' => 'Invalid period_type'];
        $sql .= ' AND period_type = ?'; $params[] = $args['period_type'];
    }
    $sql .= ' ORDER BY period_start DESC, id DESC LIMIT 100';
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function handle_get_report(PDO $db, array $args): array {
    $uid = current_user_id();
    $max = max(500, min(30000, (int)($args['max_chars'] ?? 12000)));
    $id = (int)($args['id'] ?? 0);
    if ($id > 0) {
        $st = $db->prepare('SELECT * FROM reports WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        $r = $st->fetch();
        if (!$r) return ['error' => '报告不存在'];
    } else {
        $pt = (string)($args['period_type'] ?? '');
        if (!in_array($pt, ['daily', 'weekly', 'monthly', 'yearly'], true)) return ['error' => '请提供 id 或有效的 period_type'];
        [$pk, $start, $end, $title] = compute_period($pt, (string)($args['period_key'] ?? ''));
        $st = $db->prepare('SELECT * FROM reports WHERE period_type = ? AND period_key = ? AND user_id = ?');
        $st->execute([$pt, $pk, $uid]);
        $r = $st->fetch();
        if (!$r) return ['exists' => false, 'period_type' => $pt, 'period_key' => $pk, 'period_start' => $start, 'period_end' => $end, 'title' => $title];
    }
    $cs = $db->prepare('SELECT COUNT(*) FROM attachments WHERE entity_type = "report" AND entity_id = ? AND user_id = ?');
    $cs->execute([(int)$r['id'], $uid]);
    $r['attachment_count'] = (int)$cs->fetchColumn();
    $r['content_md'] = ai_truncate((string)$r['content_md'], $max);
    unset($r['user_id']);
    return $r;
}

function handle_generate_report(PDO $db, array $args): array {
    @set_time_limit(150);
    try {
        $report = reports_generate(
            $db, current_user_id(),
            (string)($args['period_type'] ?? ''),
            (string)($args['period_key'] ?? ''),
            (string)($args['note'] ?? '')
        );
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    unset($report['user_id']);
    $report['content_md'] = ai_truncate((string)$report['content_md'], 12000);
    $report['_notice'] = '📊 已生成报告：' . $report['title'];
    return $report;
}

function handle_delete_report(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT id, title FROM reports WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    $row = $st->fetch();
    if (!$row) return ['error' => '报告不存在'];
    delete_attachments($db, 'report', [$id]);
    $db->prepare('DELETE FROM reports WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    return ['deleted' => true, 'id' => $id, 'title' => $row['title'], '_notice' => '🗑️ 已删除报告：' . $row['title']];
}

// ===== ATTACHMENT HANDLERS =====

function handle_list_attachments(PDO $db, array $args): array {
    $type = (string)($args['entity_type'] ?? '');
    $eid = (int)($args['entity_id'] ?? 0);
    if (!in_array($type, ['task', 'worklog_note', 'result', 'report', 'mail_message'], true) || !$eid) {
        return ['error' => 'entity_type 或 entity_id 无效'];
    }
    $st = $db->prepare('SELECT id, entity_type, entity_id, file_name, mime, size, created_at,
                               (extracted_text IS NOT NULL AND extracted_text <> "") AS has_text
                        FROM attachments WHERE entity_type = ? AND entity_id = ? AND user_id = ? ORDER BY created_at DESC');
    $st->execute([$type, $eid, current_user_id()]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['size'] = (int)$r['size']; $r['has_text'] = (int)$r['has_text']; }
    unset($r);
    return $rows;
}

function handle_get_attachment_text(PDO $db, array $args): array {
    $id = (int)($args['id'] ?? 0);
    $max = max(500, min(20000, (int)($args['max_chars'] ?? 8000)));
    $st = $db->prepare('SELECT id, entity_type, entity_id, file_name, mime, size, extracted_text FROM attachments WHERE id = ? AND user_id = ?');
    $st->execute([$id, current_user_id()]);
    $row = $st->fetch();
    if (!$row) return ['error' => '附件不存在'];
    return [
        'id' => (int)$row['id'], 'entity_type' => $row['entity_type'], 'entity_id' => (int)$row['entity_id'],
        'file_name' => $row['file_name'], 'mime' => $row['mime'], 'size' => (int)$row['size'],
        'text' => ai_truncate((string)$row['extracted_text'], $max),
    ];
}

function handle_delete_attachment(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT id, file_name, stored_name FROM attachments WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    $a = $st->fetch();
    if (!$a) return ['error' => '附件不存在'];
    if ($a['stored_name'] !== '') {
        $path = attachments_dir() . '/' . $a['stored_name'];
        if (is_file($path)) @unlink($path);
    }
    $db->prepare('DELETE FROM attachments WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    return ['deleted' => true, 'id' => $id, 'file_name' => $a['file_name']];
}

// ===== WEATHER, CALENDAR META, BAZI, SKILLS HANDLERS =====

function handle_get_weather(PDO $db, array $args): array {
    $date = (string)($args['date'] ?? today());
    if (!validate_date($date)) return ['error' => 'Invalid date'];
    $loc = get_server_location($db);
    $city = (string)($loc['city'] ?? 'Beijing');
    $stmt = $db->prepare('SELECT data_json, updated_at FROM weather_cache WHERE date = ? AND city = ?');
    $stmt->execute([$date, $city]);
    $row = $stmt->fetch();

    $forceFetch = !empty($args['fetch']);
    $autoToday = ($date === today()) && (!$row || (time() - strtotime($row['updated_at']) > 3600));
    if ($forceFetch || $autoToday) {
        try {
            $weather = fetch_weather((float)$loc['lat'], (float)$loc['lon'], $date, $city);
            weather_cache_save($db, $date, $city, $weather);
            return $weather;
        } catch (Throwable $e) {
            if ($row) return json_decode($row['data_json'], true) ?: [];
            return ['error' => $e->getMessage()];
        }
    }
    if ($row) return json_decode($row['data_json'], true) ?: [];
    $stmt2 = $db->prepare('SELECT data_json FROM weather_cache WHERE date = ? ORDER BY updated_at DESC LIMIT 1');
    $stmt2->execute([$date]);
    $row2 = $stmt2->fetch();
    return $row2 ? (json_decode($row2['data_json'], true) ?: []) : [];
}

function handle_set_weather_location(PDO $db, array $args): array {
    $city = trim((string)($args['city'] ?? ''));
    $lat = (float)($args['lat'] ?? 999);
    $lon = (float)($args['lon'] ?? 999);
    if ($city === '') return ['error' => '城市名不能为空'];
    if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) return ['error' => '经纬度超出有效范围'];
    $loc = ['lat' => $lat, 'lon' => $lon, 'city' => $city, 'ts' => time()];
    save_server_location($db, $loc);
    $db->exec("DELETE FROM weather_cache WHERE date != '2000-01-01'");
    return $loc + ['saved' => true, '_notice' => "📍 已切换天气城市：{$city}"];
}

function handle_get_calendar_meta(PDO $db, array $args): array {
    if (!empty($args['month'])) {
        $month = (string)$args['month'];
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) return ['error' => 'month 格式应为 YYYY-MM'];
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        $stmt = $db->prepare('SELECT * FROM calendar_meta WHERE date BETWEEN ? AND ? ORDER BY date');
        $stmt->execute([$start, $end]);
        return $stmt->fetchAll();
    }
    $date = (string)($args['date'] ?? today());
    if (!validate_date($date)) return ['error' => 'Invalid date'];
    $stmt = $db->prepare('SELECT * FROM calendar_meta WHERE date = ?');
    $stmt->execute([$date]);
    return $stmt->fetchAll();
}

function handle_save_calendar_meta(PDO $db, array $args): array {
    $dates = $args['dates'] ?? [];
    if (!is_array($dates) || !$dates) return ['error' => 'dates 数组不能为空'];
    $stmt = $db->prepare(
        'INSERT INTO calendar_meta (date, lunar_month, lunar_day, solar_term, holiday_name, is_holiday, is_workday)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
         lunar_month = VALUES(lunar_month), lunar_day = VALUES(lunar_day),
         solar_term = VALUES(solar_term), holiday_name = VALUES(holiday_name),
         is_holiday = VALUES(is_holiday), is_workday = VALUES(is_workday)'
    );
    $saved = 0;
    foreach ($dates as $d) {
        if (!is_array($d) || empty($d['date']) || !validate_date((string)$d['date'])) continue;
        $stmt->execute([
            $d['date'], $d['lunar_month'] ?? '', $d['lunar_day'] ?? '',
            $d['solar_term'] ?? '', $d['holiday_name'] ?? '',
            (int)!empty($d['is_holiday']), (int)!empty($d['is_workday']),
        ]);
        $saved++;
    }
    return ['saved' => $saved];
}

function handle_get_bazi_analysis(PDO $db, array $args): array {
    $uid = current_user_id();
    if (!empty($args['lookup'])) {
        $before = (!empty($args['before']) && validate_date((string)$args['before'])) ? (string)$args['before'] : null;
        $out = [];
        $stmt = $db->prepare('SELECT * FROM bazi_analysis WHERE user_id = ? AND type = ? AND gan_zhi = ?'
            . ($before ? ' AND date_key <= ?' : '') . ' ORDER BY date_key DESC, id DESC LIMIT 1');
        foreach (explode(',', (string)$args['lookup']) as $pair) {
            $pair = trim($pair);
            if ($pair === '' || !str_contains($pair, ':')) continue;
            [$type, $gz] = explode(':', $pair, 2);
            $type = trim($type); $gz = trim($gz);
            if ($type === '' || $gz === '') continue;
            $params = [$uid, $type, $gz];
            if ($before) $params[] = $before;
            $stmt->execute($params);
            if ($row = $stmt->fetch()) $out[$type] = $row;
        }
        return $out;
    }
    $date = (string)($args['date'] ?? today());
    $type = $args['type'] ?? null;
    $sql = 'SELECT * FROM bazi_analysis WHERE date_key = ? AND user_id = ?';
    $params = [$date, $uid];
    if ($type) { $sql .= ' AND type = ?'; $params[] = $type; }
    $sql .= ' ORDER BY FIELD(type,"dayun","liunian","liuyue","liuri"), id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function handle_save_bazi_analysis(PDO $db, array $args): array {
    $date = (string)($args['date'] ?? today());
    if (!validate_date($date)) return ['error' => 'Invalid date'];
    $type = (string)($args['type'] ?? '');
    if (!in_array($type, ['dayun', 'liunian', 'liuyue', 'liuri'], true)) return ['error' => 'Invalid type'];
    $defaultLabel = ['dayun' => '大运', 'liunian' => '流年', 'liuyue' => '流月', 'liuri' => '流日'][$type];
    $label = trim((string)($args['period_label'] ?? '')) ?: $defaultLabel;
    $stmt = $db->prepare('INSERT INTO bazi_analysis (user_id, date_key, type, period_label, gan_zhi, shi_shen, analysis)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE gan_zhi=VALUES(gan_zhi), shi_shen=VALUES(shi_shen), analysis=VALUES(analysis)');
    $stmt->execute([
        current_user_id(), $date, $type, $label,
        (string)($args['gan_zhi'] ?? ''), (string)($args['shi_shen'] ?? ''), (string)($args['analysis'] ?? ''),
    ]);
    return ['saved' => true, 'date' => $date, 'type' => $type, 'period_label' => $label];
}

function handle_list_skills(PDO $db, array $args): array {
    $stmt = $db->query('SELECT id, name, description, file_path, enabled, updated_at FROM ai_skills ORDER BY name');
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['enabled'] = (int)$r['enabled']; }
    unset($r);
    return $rows;
}

function handle_toggle_skill(PDO $db, array $args): array {
    if (!function_exists('is_admin') || !is_admin()) return ['error' => '仅管理员可启用或停用技能'];
    $id = (int)($args['id'] ?? 0);
    $enabled = !empty($args['enabled']) ? 1 : 0;
    $st = $db->prepare('UPDATE ai_skills SET enabled = ? WHERE id = ?');
    $st->execute([$enabled, $id]);
    if (!$st->rowCount()) {
        $chk = $db->prepare('SELECT id FROM ai_skills WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetchColumn()) return ['error' => '技能不存在'];
    }
    return ['ok' => true, 'id' => $id, 'enabled' => $enabled];
}
