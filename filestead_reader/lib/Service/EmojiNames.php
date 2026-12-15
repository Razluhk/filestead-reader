<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

/**
 * The short names for emoji that GitHub established and half the world now
 * writes into Markdown, mapped to the characters they stand for.
 *
 * This is a list of the names that actually turn up in documents, not the full
 * catalogue of several thousand: a name that is not in it stays visible as the
 * text it is, which is the honest outcome and never worse than what a reader
 * sees today. Adding a name is one line.
 *
 * Only characters are used, never an image, because the document is served
 * without any outside resources and has to stay that way.
 */
final class EmojiNames {
    /** @return array<string, string> short name without colons to character */
    public static function all(): array {
        return [
            // Faces and people
            'smile' => '😄', 'smiley' => '😃', 'grin' => '😁', 'grinning' => '😀',
            'laughing' => '😆', 'joy' => '😂', 'rofl' => '🤣', 'sweat_smile' => '😅',
            'wink' => '😉', 'blush' => '😊', 'slightly_smiling_face' => '🙂',
            'upside_down_face' => '🙃', 'yum' => '😋', 'sunglasses' => '😎',
            'heart_eyes' => '😍', 'kissing_heart' => '😘', 'thinking' => '🤔',
            'neutral_face' => '😐', 'expressionless' => '😑', 'no_mouth' => '😶',
            'smirk' => '😏', 'unamused' => '😒', 'roll_eyes' => '🙄', 'grimacing' => '😬',
            'relieved' => '😌', 'pensive' => '😔', 'sleepy' => '😪', 'sleeping' => '😴',
            'mask' => '😷', 'nerd_face' => '🤓', 'confused' => '😕', 'worried' => '😟',
            'frowning_face' => '🙁', 'open_mouth' => '😮', 'astonished' => '😲',
            'flushed' => '😳', 'scream' => '😱', 'fearful' => '😨', 'cold_sweat' => '😰',
            'disappointed' => '😞', 'sob' => '😭', 'cry' => '😢', 'weary' => '😩',
            'tired_face' => '😫', 'triumph' => '😤', 'rage' => '😡', 'angry' => '😠',
            'exploding_head' => '🤯', 'shushing_face' => '🤫', 'zipper_mouth_face' => '🤐',
            'partying_face' => '🥳', 'star_struck' => '🤩', 'innocent' => '😇',
            'smiling_imp' => '😈', 'ghost' => '👻', 'alien' => '👽', 'robot' => '🤖',
            'skull' => '💀', 'poop' => '💩', 'clown_face' => '🤡',
            'wave' => '👋', 'raised_hand' => '✋', 'ok_hand' => '👌', 'v' => '✌️',
            'crossed_fingers' => '🤞', 'thumbsup' => '👍', '+1' => '👍',
            'thumbsdown' => '👎', '-1' => '👎', 'clap' => '👏', 'raised_hands' => '🙌',
            'pray' => '🙏', 'muscle' => '💪', 'point_right' => '👉', 'point_left' => '👈',
            'point_up' => '☝️', 'point_down' => '👇', 'writing_hand' => '✍️',
            'handshake' => '🤝', 'facepalm' => '🤦', 'shrug' => '🤷',
            'eyes' => '👀', 'brain' => '🧠', 'ear' => '👂',

            // Marks, arrows and status
            'white_check_mark' => '✅', 'heavy_check_mark' => '✔️', 'ballot_box_with_check' => '☑️',
            'x' => '❌', 'negative_squared_cross_mark' => '❎', 'heavy_multiplication_x' => '✖️',
            'warning' => '⚠️', 'exclamation' => '❗', 'grey_exclamation' => '❕',
            'question' => '❓', 'grey_question' => '❔', 'bangbang' => '‼️',
            'no_entry' => '⛔', 'no_entry_sign' => '🚫', 'heavy_plus_sign' => '➕',
            'heavy_minus_sign' => '➖', 'heavy_division_sign' => '➗',
            'arrow_right' => '➡️', 'arrow_left' => '⬅️', 'arrow_up' => '⬆️',
            'arrow_down' => '⬇️', 'arrows_counterclockwise' => '🔄', 'recycle' => '♻️',
            'red_circle' => '🔴', 'large_blue_circle' => '🔵', 'green_circle' => '🟢',
            'yellow_circle' => '🟡', 'orange_circle' => '🟠', 'white_circle' => '⚪',
            'black_circle' => '⚫', 'small_red_triangle' => '🔺', 'small_red_triangle_down' => '🔻',
            'star' => '⭐', 'star2' => '🌟', 'sparkles' => '✨', 'boom' => '💥',
            'zap' => '⚡', 'fire' => '🔥', 'droplet' => '💧', 'snowflake' => '❄️',
            'sunny' => '☀️', 'cloud' => '☁️', 'rainbow' => '🌈', 'moon' => '🌙',
            'earth_africa' => '🌍', 'earth_americas' => '🌎', 'earth_asia' => '🌏',

            // Work, tools and objects
            'rocket' => '🚀', 'bug' => '🐛', 'wrench' => '🔧', 'hammer' => '🔨',
            'hammer_and_wrench' => '🛠️', 'gear' => '⚙️', 'nut_and_bolt' => '🔩',
            'lock' => '🔒', 'unlock' => '🔓', 'key' => '🔑', 'shield' => '🛡️',
            'mag' => '🔍', 'mag_right' => '🔎', 'bulb' => '💡', 'flashlight' => '🔦',
            'battery' => '🔋', 'electric_plug' => '🔌', 'computer' => '💻',
            'desktop_computer' => '🖥️', 'keyboard' => '⌨️', 'printer' => '🖨️',
            'floppy_disk' => '💾', 'cd' => '💿', 'iphone' => '📱', 'telephone' => '☎️',
            'satellite' => '📡', 'camera' => '📷', 'movie_camera' => '🎥',
            'microphone' => '🎤', 'headphones' => '🎧', 'speaker' => '🔊', 'mute' => '🔇',
            'bell' => '🔔', 'no_bell' => '🔕', 'loudspeaker' => '📢', 'mega' => '📣',
            'book' => '📖', 'books' => '📚', 'notebook' => '📓', 'page_facing_up' => '📄',
            'clipboard' => '📋', 'pushpin' => '📌', 'paperclip' => '📎', 'link' => '🔗',
            'calendar' => '📅', 'date' => '📆', 'chart_with_upwards_trend' => '📈',
            'chart_with_downwards_trend' => '📉', 'bar_chart' => '📊', 'card_index' => '📇',
            'file_folder' => '📁', 'open_file_folder' => '📂', 'card_file_box' => '🗃️',
            'wastebasket' => '🗑️', 'package' => '📦', 'inbox_tray' => '📥',
            'outbox_tray' => '📤', 'envelope' => '✉️', 'email' => '📧',
            'memo' => '📝', 'pencil2' => '✏️', 'black_nib' => '✒️', 'scissors' => '✂️',
            'straight_ruler' => '📏', 'triangular_ruler' => '📐', 'balance_scale' => '⚖️',
            'money_with_wings' => '💸', 'moneybag' => '💰', 'credit_card' => '💳',
            'gem' => '💎', 'crown' => '👑', 'trophy' => '🏆', 'medal_sports' => '🏅',
            'dart' => '🎯', 'game_die' => '🎲', 'jigsaw' => '🧩', 'gift' => '🎁',
            'balloon' => '🎈', 'tada' => '🎉', 'confetti_ball' => '🎊', 'sparkler' => '🎇',
            'hourglass' => '⌛', 'hourglass_flowing_sand' => '⏳', 'watch' => '⌚',
            'alarm_clock' => '⏰', 'stopwatch' => '⏱️', 'traffic_light' => '🚦',
            'construction' => '🚧', 'anchor' => '⚓', 'airplane' => '✈️', 'car' => '🚗',
            'truck' => '🚚', 'train' => '🚆', 'ship' => '🚢', 'house' => '🏠',
            'office' => '🏢', 'factory' => '🏭', 'hospital' => '🏥', 'bank' => '🏦',
            'department_store' => '🏬', 'school' => '🏫', 'wave_flag' => '🚩',
            'checkered_flag' => '🏁', 'triangular_flag_on_post' => '🚩',

            // Hearts, nature and food
            'heart' => '❤️', 'orange_heart' => '🧡', 'yellow_heart' => '💛',
            'green_heart' => '💚', 'blue_heart' => '💙', 'purple_heart' => '💜',
            'black_heart' => '🖤', 'white_heart' => '🤍', 'broken_heart' => '💔',
            'sparkling_heart' => '💖', 'heartpulse' => '💗', 'cupid' => '💘',
            'seedling' => '🌱', 'herb' => '🌿', 'four_leaf_clover' => '🍀',
            'evergreen_tree' => '🌲', 'deciduous_tree' => '🌳', 'palm_tree' => '🌴',
            'cactus' => '🌵', 'tulip' => '🌷', 'rose' => '🌹', 'sunflower' => '🌻',
            'apple' => '🍎', 'banana' => '🍌', 'cherries' => '🍒', 'grapes' => '🍇',
            'lemon' => '🍋', 'strawberry' => '🍓', 'watermelon' => '🍉', 'carrot' => '🥕',
            'bread' => '🍞', 'cheese' => '🧀', 'pizza' => '🍕', 'hamburger' => '🍔',
            'fries' => '🍟', 'taco' => '🌮', 'popcorn' => '🍿', 'cake' => '🍰',
            'birthday' => '🎂', 'cookie' => '🍪', 'chocolate_bar' => '🍫',
            'candy' => '🍬', 'honey_pot' => '🍯', 'coffee' => '☕', 'tea' => '🍵',
            'beer' => '🍺', 'beers' => '🍻', 'wine_glass' => '🍷', 'cocktail' => '🍸',
            'tropical_drink' => '🍹', 'champagne' => '🍾',
            'dog' => '🐶', 'cat' => '🐱', 'mouse' => '🐭', 'hamster' => '🐹',
            'rabbit' => '🐰', 'fox_face' => '🦊', 'bear' => '🐻', 'panda_face' => '🐼',
            'koala' => '🐨', 'tiger' => '🐯', 'lion' => '🦁', 'cow' => '🐮',
            'pig' => '🐷', 'frog' => '🐸', 'monkey_face' => '🐵', 'penguin' => '🐧',
            'bird' => '🐦', 'baby_chick' => '🐤', 'owl' => '🦉', 'bat' => '🦇',
            'wolf' => '🐺', 'horse' => '🐴', 'unicorn' => '🦄', 'bee' => '🐝',
            'butterfly' => '🦋', 'snail' => '🐌', 'beetle' => '🐞', 'ant' => '🐜',
            'spider' => '🕷️', 'turtle' => '🐢', 'snake' => '🐍', 'dragon' => '🐉',
            'whale' => '🐳', 'dolphin' => '🐬', 'fish' => '🐟', 'octopus' => '🐙',
            'crab' => '🦀', 'shark' => '🦈', 'elephant' => '🐘', 'sheep' => '🐑',
        ];
    }
}
