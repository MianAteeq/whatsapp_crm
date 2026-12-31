<?php

namespace App\Modules\InteractiveMenus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InteractiveMenuOption extends Model
{
    protected $table = 'interactive_menu_options';

    public const ACTION_SEND_TEXT = 'send_text';
    public const ACTION_OPEN_SUBMENU = 'open_submenu';
    public const ACTION_SEND_LIST = 'send_interactive_list';
    public const ACTION_SEND_BUTTONS = 'send_reply_buttons';
    public const ACTION_ASSIGN_AGENT = 'assign_agent';
    public const ACTION_TRANSFER_HUMAN = 'transfer_to_human';
    public const ACTION_ADD_TAG = 'add_customer_tag';
    public const ACTION_UPDATE_FIELD = 'update_customer_field';
    public const ACTION_CREATE_LEAD = 'create_lead';
    public const ACTION_TRIGGER_WORKFLOW = 'trigger_workflow';
    public const ACTION_END_CONVERSATION = 'end_conversation';

    protected $fillable = [
        'menu_id',
        'section_id',
        'option_id',
        'title',
        'description',
        'action_type',
        'action_configuration',
        'sort_order',
    ];

    protected $casts = [
        'action_configuration' => 'array',
    ];

    public function menu(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenu::class, 'menu_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenuSection::class, 'section_id');
    }
}
