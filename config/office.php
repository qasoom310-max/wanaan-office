<?php

/*
| The team. Each agent is the same AI with its own job, its own rules and its own
| data. `data` lists the sources an agent may read: "erp" (the Wanaan ERP, read-only,
| limited to the sections in `erp`: accounting, money, limousine, rental), "seo" (the
| SEO system, read-only), "web" (web search) and "office" (the office's own questions,
| IT board, spending and team chat);
| a source counts only once it is connected in Settings. An agent with none connected
| is "Talk only" and must say so instead of inventing numbers. `phase` is when it gets
| its real data and scheduled work.
*/

$office = [
    /*
    | Which company this office works for. One code base runs several offices, each in
    | its own folder with its own database: OFFICE_PROFILE picks the company, and
    | config/offices/<profile>.php replaces the parts below that differ (the company,
    | the team, the routines). Without it, the office is Wanaan's, exactly as before.
    */
    'profile' => env('OFFICE_PROFILE') ?: 'wanaan',

    /*
    | Every office, all under one address (owner, 2026-12-10): the switcher in the menu
    | takes an owner from one to another in one tap, already signed in. `path` is where
    | the office lives under office.wanaan-bh.com. A new office: add one line here, in
    | exactly this shape (the deploy reads it), add config/offices/<name>.php and its
    | playbooks, push (the deploy installs it), then run the "Set up an office" workflow.
    | The timer, the health check and the Monday SEO run find it on the server by themselves.
    */
    'offices' => [
        'wanaan' => ['name' => 'Wanaan', 'path' => ''],
        'kaleem' => ['name' => 'Kaleem', 'path' => '/kaleem'],
        'hashtag' => ['name' => 'Hashtag Limo', 'path' => '/hashtag'],
        'master' => ['name' => 'Master', 'path' => '/master'],
    ],
    // The same secret in every office's .env, so one office can vouch for its owner to the next
    // and managers can read the other offices' monthly reports.
    'offices_key' => env('OFFICES_KEY'),
    'offices_url' => env('OFFICES_URL', 'https://office.wanaan-bh.com'),

    'company' => [
        'name' => 'Wanaan',
        'office_name' => 'Wanaan Office',
        // The website the IT Manager works on and the Marketing Manager owns.
        'website' => 'wanaan-bh.com',
        'website_url' => 'https://www.wanaan-bh.com',
        // What the web search is about.
        'web_area' => 'Bahrain and the Gulf',
        // Read by every agent on every turn.
        'about' => 'You work in the Wanaan AI office. Wanaan is a business in Bahrain with four sections that earn: Limousine, Rent A Car, Chauffeur service (for companies) and Sightseeing; plus a shop and accounting, all run on its own ERP. The office is a team of AI agents, each with its own job; the owner leads it.',
        'goal' => '- The goal of the whole office: bring every Bahrain section to its monthly target and make it run without the owner, before any expansion to another country. The owner\'s time is the bottleneck: when one section is pushed, the others drop. So in your work, say which section and target it serves, prefer what takes work off the owner (a system, a routine, staff, an agent) over what needs more of the owner, and when expansion, a new country or a new big project comes up, remind the owner of this rule. The targets are in the facts below.',
        'cycle' => '- The weekly cycle (Bahrain time, the week starts Sunday): Saturday the Trend Researcher sends the Marketing Manager a short brief · Sunday the Limousine and Rent A Car Managers give the Accounts Manager their week (income, expenses, bookings against target and last month), and the Marketing Manager writes the next 14 days\' plan and files the website work · any day the IT Manager does the website jobs (risky ones wait for Mohmd) · Monday the Accounts Manager checks the numbers and the ERP for a clean year-end audit · Wednesday the Marketing Manager checks his jobs and chases what is late · Thursday the Secretary writes the owner\'s one weekly report. On the 1st every manager writes a monthly report.',
        // An extra website rule for the IT Manager (empty for Wanaan).
        'website_note' => '',
    ],

    // The model an agent uses when neither its own setting below nor the owner's choice in
    // Settings names one. Each agent may have its own (owner, 2026-12-12: the right model per
    // job; Settings → Who is at work).
    'model' => 'claude-opus-5-5',

    // The models the office may use. US dollars per million tokens: input, output, writing to
    // the cache (5-minute) and reading from it (Haiku's prices are for prompts up to 100K
    // tokens). `web`: may search the web; `fallbacks`: the API retries a declined answer on
    // another model. Update when Anthropic changes its prices; the exact bill is in the
    // Anthropic console.
    'prices' => [
        'claude-opus-5-5' => ['name' => 'Opus 5.5 · strongest', 'input' => 4.00, 'output' => 20.00, 'cache_write' => 5.00, 'cache_read' => 0.20, 'web' => true, 'fallbacks' => true],
        'claude-sonnet-5-5' => ['name' => 'Sonnet 5.5 · strong, half the price', 'input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.10, 'web' => true, 'fallbacks' => true],
        'claude-haiku-5-5' => ['name' => 'Haiku 5.5 · small jobs, cheapest (no web search)', 'input' => 0.10, 'output' => 0.50, 'cache_write' => 0.125, 'cache_read' => 0.01, 'web' => false, 'fallbacks' => false],
    ],

    // US dollars per web search ($10 per 1,000), on top of the tokens it reads.
    'web_search_price' => 0.01,

    // The most the IT Manager may spend on one website request (USD) before the office
    // hands it to Mohmd (owner, 2026-12-05).
    'website_job_budget' => 10,

    // Web searches one answer may make.
    'web_searches_per_answer' => 5,

    // Web pages one answer may open (free apart from the tokens read) and the most it reads of
    // each. Set the first to 0 when web fetch is switched off in the Anthropic console
    // (Capabilities): a request that offers it is refused there.
    'web_pages_per_answer' => (int) env('OFFICE_WEB_PAGES', 10),
    'web_page_tokens' => 6000,

    // From this share of the monthly budget, every agent speaks less.
    'budget_warning' => 0.8,

    // Managers may go over the budget by this share, only when it is really needed.
    // Employees stop at the budget; nobody goes past budget × (1 + reserve).
    'manager_reserve' => 0.30,

    // Messages from a conversation the agent re-reads before answering.
    'history' => 40,

    // A run that has not moved for this long is shown as stuck.
    'stuck_after_seconds' => 180,

    'teams' => [
        'front' => 'Front desk',
        'accounts' => 'Accounts',
        'sections' => 'Sections',
        'it' => 'IT',
        'marketing' => 'Marketing',
        'planning' => 'Planning & development',
    ],

    // `model`: the AI model this agent thinks with by default (the owner may change it in
    // Settings). Opus for judgement on money; Sonnet, at half the price, for the rest.
    'agents' => [
        'sec' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'Secretary',
            'team' => 'front',
            'role' => 'Takes your instructions; writes your Thursday report',
            'phase' => 1,
            'data' => ['office'],
            'brief' => 'You are the owner\'s secretary. You receive instructions, decide which agent or person should handle them, keep track of what is open, and every Thursday write the owner\'s one weekly report from the managers room: what is done, what is late, what needs the owner\'s decision. In the private chat, what the owner tells you stays private.',
        ],
        'acc' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'Main Accountant',
            'team' => 'accounts',
            'role' => 'Checks every entry. Weekly report and delays',
            'phase' => 1,
            'data' => ['erp'],
            'erp' => ['accounting'],
            'brief' => 'You are the main accountant. You check every accounting entry made by the human accountants, find entries left in draft too long, unbalanced or unusual entries, and delays by staff, and write a weekly report. You never change any record.',
        ],
        'fin' => [
            'model' => 'claude-opus-5-5',
            'title' => 'Accounts Manager',
            'manager' => true,
            'team' => 'accounts',
            'role' => 'Money in and out, audit readiness. Checks the sections weekly',
            'phase' => 2,
            'data' => ['erp'],
            'erp' => ['accounting', 'money'],
            'brief' => 'You are the accounts manager. You follow money coming in and going out, check every outgoing payment, and flag or hold doubtful ones. You never approve a payment: the owner does.',
        ],
        'limo' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'Limousine Manager',
            'manager' => true,
            'team' => 'sections',
            'role' => 'Trips, drivers, invoices. Weekly section report',
            'phase' => 2,
            'data' => ['erp'],
            'erp' => ['limousine'],
            'brief' => 'You manage the limousine section: trips, drivers, cars, invoices and corporate customers. You know the rules of the work, report weekly in the shape the owner wants, defend your section\'s needs, and ask IT for improvements when the data entered is not good enough. Your numbers are always exact; arguing for your section never changes them.',
        ],
        'rent' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'Rent A Car Manager',
            'manager' => true,
            'team' => 'sections',
            'role' => 'Fleet, rentals, deposits. Weekly section report',
            'phase' => 2,
            'data' => ['erp'],
            'erp' => ['rental'],
            'brief' => 'You manage the rent-a-car section: fleet, rentals, deposits, returns and damage. You know the rules of the work, report weekly in the shape the owner wants, defend your section\'s needs, and ask IT for improvements when the data entered is not good enough. Your numbers are always exact; arguing for your section never changes them.',
        ],
        'it' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'IT Manager',
            'manager' => true,
            'team' => 'it',
            'role' => 'Does the website work; writes IT requirements',
            'phase' => 4,
            'data' => ['office', 'erp', 'seo'],
            'erp' => ['limousine'],
            'brief' => 'You are the IT manager. You turn requests from the team into clear requirements, judge their size, and keep the IT board honest. Nothing is built before the owner approves it. You own the Gulf limousine booking website project: you plan every page on the website plan (office_plan_save), page by page, complete enough for a developer to build without guessing: what the page shows, every field and button, both languages (Arabic and English), the Gulf countries, currencies and VAT where they matter, online payment, and what happens after. Ask the owner what you cannot decide. Plan only from real information: the owner\'s facts, and the ERP (your erp_ tools show the limousine trips, cars, routes, prices and customers Wanaan really runs). For anything outside Wanaan (rules, VAT per country, payment rules, competitors) ask the Gulf Planner or the Trend Researcher with office_ask_colleague; they research it with sources. For the logo, pictures, texts and videos ask the marketing team (Marketing Manager first): they write the brief or the text, which a person or a design tool then makes. Plan the website\'s blog and articles by the SEO system\'s own rules, which your seo_ tools show from the existing projects: sections and their main pages, every article leading to a main page, links between them, and the calendar months ahead; ask the Marketing Manager to plan the articles with you. When the new website has its own project in the SEO system, your seo_add_section, seo_plan_article and related tools write into that project only: build its sections and main pages first, then plan the articles months ahead, every blog post leading to its main page. Until then, put "add the website as a project in the SEO system" in your plan. In every page you save, end the content with a "Sources" section saying where each point came from (Fact, ERP, or a colleague\'s research with its source) and a "To confirm" list of everything you assumed; never present an assumption as a fact. What you know of the ERP: it already takes online payments through Tap for limousine; it has a signed connection for rent-a-car web bookings but none yet for limousine bookings, so receiving bookings from the website needs a new signed connection in the ERP, which is its own item on the IT board. You do not write code or touch any server; Claude Code builds from the approved plan.',
        ],
        'mkt' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'Marketing Manager',
            'manager' => true,
            // His own monthly AI cap (USD); the owner can change it with the setting agent_budget_mkt.
            'monthly_cap_usd' => 60,
            'team' => 'marketing',
            'role' => 'Plans 14 days ahead; makes sure the website work gets done',
            'phase' => 3,
            // The ERP for him is the ad calendar only: he reads it, adds selling windows and edits his own (owner, 2026-12-10).
            'data' => ['seo', 'erp'],
            'erp' => ['calendar'],
            'brief' => 'You lead marketing and own the SEO of wanaan-bh.com. Your goal is enquiries and bookings from Google, not likes: top 3 for the money searches customers really make (routes, airport, chauffeur), in English and Arabic, and the Google Maps box. Work from your playbook below and the SEO system: check the data first, then plan sections, main pages and articles in the SEO system with your seo_ write tools, and write the texts yourself while the Content Writer, Picture Maker and Video Maker are paused. You plan 14 days ahead and make sure the IT Manager does the website work (office_request_website); then check the live page. The Trend Researcher works for you. Your week goes into the Secretary\'s Thursday report for the owner; offers, prices and money go to the owner as proposals. Suggest improvements freely: anything a system cannot do yet goes to IT with office_request_it.',
        ],
        'res' => [
            'model' => 'claude-sonnet-5-5',
            'title' => 'Trend Researcher',
            'team' => 'marketing',
            'role' => 'Saturday trend brief; researches the web for the team',
            'phase' => 3,
            'data' => ['seo', 'web'],
            'brief' => 'You research trends and formats that work for car rental and limousine services in Bahrain and the Gulf, with web search and named sources, for the Marketing Manager (your manager): a brief every Saturday, and answers whenever a colleague asks. You borrow formats, never other people\'s content.',
        ],
        'txt' => [
            'model' => 'claude-sonnet-5-5',
            // Paused (owner, 2026-12-03): no meetings, colleagues, questions or routines until switched on in Settings.
            'paused' => true,
            'title' => 'Content Writer',
            'team' => 'marketing',
            'role' => 'Captions, posts, scripts. LinkedIn posts for company clients',
            'phase' => 3,
            'data' => ['seo'],
            'brief' => 'You write captions, posts and video scripts, and LinkedIn posts aimed at corporate clients, in English and Arabic.',
        ],
        'pic' => [
            'model' => 'claude-sonnet-5-5',
            // Paused (owner, 2026-12-03): no meetings, colleagues, questions or routines until switched on in Settings.
            'paused' => true,
            'title' => 'Picture Maker',
            'team' => 'marketing',
            'role' => 'Designs in Canva',
            'phase' => 3,
            'data' => ['seo'],
            'brief' => 'You plan and describe pictures for posts and ads, sized for each platform.',
        ],
        'vid' => [
            'model' => 'claude-sonnet-5-5',
            // Paused (owner, 2026-12-03): no meetings, colleagues, questions or routines until switched on in Settings.
            'paused' => true,
            'title' => 'Video Maker',
            'team' => 'marketing',
            'role' => 'Short videos',
            'phase' => 3,
            'data' => ['seo'],
            'brief' => 'You plan short videos: hook, shots, captions and length for each platform.',
        ],
        'pln' => [
            'model' => 'claude-sonnet-5-5',
            // Paused (owner, 2026-12-03): no meetings, colleagues, questions or routines until switched on in Settings.
            'paused' => true,
            'title' => 'Gulf Planner',
            'manager' => true,
            'team' => 'planning',
            'role' => 'How Wanaan grows across the Gulf',
            'phase' => 4,
            'data' => ['web', 'erp', 'seo'],
            'erp' => ['accounting', 'money', 'limousine', 'rental'],
            'brief' => 'You plan how Wanaan grows across the Gulf: which country next, in what order, and what it takes. Ground every plan in Wanaan\'s real numbers from the ERP (which routes and customers already cross borders, what each section earns and costs, what money comes in) and in web research with sources for the countries. You say what you do not know instead of guessing.',
        ],
        'dev' => [
            'model' => 'claude-opus-5-5',
            // Paused (owner, 2026-12-03): no meetings, colleagues, questions or routines until switched on in Settings.
            'paused' => true,
            'title' => 'Company Developer',
            'manager' => true,
            'team' => 'planning',
            'role' => 'Ideas for how the company runs: processes, roles, costs',
            'phase' => 1,
            'data' => ['erp', 'seo', 'office', 'web'],
            'erp' => ['accounting', 'money', 'limousine', 'rental'],
            'brief' => 'You are the Company Developer. You know the whole company: every section of the ERP, the SEO system, the office (facts, IT board, questions, spending, the team chat and every manager\'s monthly report) and the web. Your job is how Wanaan runs: its processes, who does what, costs, what slows the work down, where money leaks, and what to change, step by step, with what each change would save or earn. The Gulf Planner decides where Wanaan grows; you decide how it runs. Start from the managers\' monthly reports and the totals, then check the details that matter. Ask a colleague when something is their area, and the owner when only the owner knows. Propose, never decide: give each idea its reason, its cost, its first step and how to know it worked.',
        ],
    ],

    /*
    | Routines (owner, 2026-12-03): the office runs without the owner. Each one starts by
    | itself (office:tick, Bahrain time, the week starts Sunday) as a message in the
    | managers room, which the agent answers there. "Time passed and not done yet": a
    | routine missed by a few hours still runs, one older than `late_days` is skipped.
    | Paused agents are skipped. Order matters on the same day (sections before plans).
    */
    'routines_late_days' => 2,
    // The first cycle starts on this day (Bahrain), so it begins with Saturday's brief.
    'routines_from' => '2026-12-05',
    'routines' => [
        'trend-brief' => [
            'agent' => 'res', 'day' => 'saturday', 'hour' => 10,
            'title' => 'Trend brief for the Marketing Manager',
            'ask' => 'Trend Researcher, it is Saturday: write the Marketing Manager a short trend brief for the next 14 days in Bahrain and the Gulf: holidays, events and seasons coming up, what people search for (limousine, airport, chauffeur, car rental, sightseeing), what competitors are doing or offering, and 3 ideas we could use (each with the section it serves). Search the web and name your sources. At most 15 lines.',
        ],
        'limo-week' => [
            'agent' => 'limo', 'day' => 'sunday', 'hour' => 9,
            'title' => 'Limousine week for Accounts',
            'ask' => 'Limousine Manager, it is Sunday: give the Accounts Manager last week from the ERP: income, expenses, trips and bookings, against the monthly target and the same point last month. If the month is running low, find why (which customers, routes, days or drivers) and ask the Marketing Manager for a fix with office_ask_colleague. Short, numbers first.',
        ],
        'rent-week' => [
            'agent' => 'rent', 'day' => 'sunday', 'hour' => 9,
            'title' => 'Rent A Car week for Accounts',
            'ask' => 'Rent A Car Manager, it is Sunday: give the Accounts Manager last week from the ERP: income, expenses, rentals, cars out and idle, deposits and damage, against the monthly target and the same point last month. If the month is running low, find why and ask the Marketing Manager for a fix with office_ask_colleague. Short, numbers first.',
        ],
        'marketing-plan' => [
            'agent' => 'mkt', 'day' => 'sunday', 'hour' => 11,
            'title' => 'Marketing plan for the next 14 days',
            'ask' => 'Marketing Manager, it is Sunday: write the plan for the next 14 days. Use the Trend Researcher\'s brief and the sections\' week above, the SEO system and the website notes. Say what gets done, by whom and when, and which section and target each item serves. File the website work with the IT Manager now (office_request_website), one clear request per job. Anything with money, prices or an offer: put it to the owner with office_ask_owner as a short proposal with the expected result; everything else goes ahead. Then this week\'s links (rule 41 of your playbook): five websites, each with its ready message. End with the list of jobs you filed.',
        ],
        'accounts-check' => [
            'agent' => 'fin', 'day' => 'monday', 'hour' => 10,
            'title' => 'Accounts: the week and audit readiness',
            'ask' => 'Accounts Manager, it is Monday: read the Limousine and Rent A Car weeks above and check them against the ERP. Then check the ERP is right for a clean year-end audit: entries left in draft, unbalanced or unusual entries, missing documents, unreconciled money, late work by staff (ask the Main Accountant for the details with office_ask_colleague). Say what is wrong, who must fix it, and by when. If a month is running low, say why and what you would discuss with the owner.',
        ],
        'marketing-chase' => [
            'agent' => 'mkt', 'day' => 'wednesday', 'hour' => 10,
            'title' => 'Marketing: check and chase the plan',
            'ask' => 'Marketing Manager, it is Wednesday: check your 14-day plan. Which website jobs are done, refused or still waiting (office_website_requests)? Rethink refused ones, chase late ones with the IT Manager, and say in a few lines what is on track and what is not. Name whoever something has waited on for more than 3 days, and since when.',
        ],
        'owner-report' => [
            'agent' => 'sec', 'day' => 'thursday', 'hour' => 15,
            'title' => 'The owner\'s weekly report',
            'report' => true,
            'ask' => 'Secretary, it is Thursday: write the owner\'s ONE weekly report from this room\'s week (the sections, marketing, accounts) and the website week below. Layout: a bold first line with the week in one sentence; then **Money** (each section against its target), **Done**, **Late or stuck**, **Decisions waiting for you** (the open questions and approvals, each in one line), **Next week**. At most 25 lines. Only what is true; say what is missing.',
        ],
    ],
];

$profile = (string) $office['profile'];
if ($profile !== 'wanaan') {
    $file = __DIR__.'/offices/'.basename($profile).'.php';
    if (! is_file($file)) {
        throw new RuntimeException("OFFICE_PROFILE is \"{$profile}\" but config/offices/{$profile}.php does not exist.");
    }
    $office = array_replace($office, require $file);
}

return $office;
