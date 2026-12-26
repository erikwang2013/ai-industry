<?php

return [

    // AgentRunner tool-loop and output limits (design 03 §5.7). Per-agent
    // definition limits override these within the same bounds.
    'max_tool_rounds' => 3,

    'qa_max_tool_rounds' => 8,

    'max_tool_rounds_cap' => 8,

    'timeout_seconds' => 30,

    'max_tokens' => 1024,

    // LLM transport retries (timeout / 5xx / connection failures only).
    'retry' => 2,

    'retry_backoff_ms' => 100,

    // Output schema repair attempts after the first invalid response.
    'repair_retries' => 2,

    'max_prompt_chars' => 65536,

    'max_tool_result_chars' => 24000,

    'max_context_chars' => 12000,

    'max_question_chars' => 2000,

    'max_output_chars' => 4000,

    'cost' => [
        'input_per_1k' => (float) env('AGENT_COST_INPUT_PER_1K', 0.001),
        'output_per_1k' => (float) env('AGENT_COST_OUTPUT_PER_1K', 0.002),
    ],

    'eval_cases_path' => base_path('resources/agent/eval_cases.json'),

];
