<div x-data="aiDraggableWidget()"
     x-init="init()"
     @resize.window.debounce.150ms="onResize()"
     @pointermove.window="onDrag($event)"
     @pointerup.window="stopDrag($event)"
     @pointercancel.window="stopDrag($event)">

    <style>
        .ai-chat-btn {
            position: fixed; width: 56px; height: 56px; 
            bottom: 120px; right: 24px;
            background-color: var(--primary-600, #4f46e5); color: white; 
            border-radius: 9999px; display: flex; align-items: center; justify-content: center; 
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); 
            cursor: grab; z-index: 9999; border: none;
            touch-action: none; user-select: none; -webkit-user-select: none;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .ai-chat-btn:hover { transform: scale(1.05); }
        .ai-chat-btn:active, .ai-chat-btn.is-dragging {
            cursor: grabbing !important;
            transform: scale(1.08);
            box-shadow: 0 25px 35px -5px rgba(0, 0, 0, 0.25), 0 15px 15px -5px rgba(0, 0, 0, 0.15);
        }

        /* Subtle Pulse Ring Animation */
        .ai-pulse-ring {
            position: absolute;
            inset: -4px;
            border-radius: 9999px;
            background-color: var(--primary-500, #4f46e5);
            opacity: 0.6;
            z-index: -1;
            pointer-events: none;
            animation: ai-pulse-expand 3.8s cubic-bezier(0.2, 0.8, 0.4, 1) infinite;
        }
        @keyframes ai-pulse-expand {
            0% {
                transform: scale(1);
                opacity: 0.6;
            }
            40%, 100% {
                transform: scale(1.45);
                opacity: 0;
            }
        }

        /* Floating Teaser Greeting Bubble */
        .ai-teaser-bubble {
            position: fixed;
            background: #ffffff;
            border-radius: 14px;
            padding: 8px 12px;
            box-shadow: 0 10px 25px -3px rgba(0, 0, 0, 0.12), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            border: 1px solid #e5e7eb;
            display: flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            user-select: none;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .ai-teaser-bubble:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 28px -3px rgba(0, 0, 0, 0.16), 0 6px 10px -2px rgba(0, 0, 0, 0.08);
        }
        .dark .ai-teaser-bubble {
            background: #1f2937;
            border-color: #374151;
            color: #f9fafb;
            box-shadow: 0 10px 25px -3px rgba(0, 0, 0, 0.4);
        }
        .ai-teaser-wave {
            font-size: 20px;
            line-height: 1;
            display: inline-block;
            transform-origin: 70% 70%;
            animation: ai-wave-hand 1.8s infinite ease-in-out;
        }
        @keyframes ai-wave-hand {
            0%, 100% { transform: rotate(0deg); }
            20%, 60% { transform: rotate(14deg); }
            40%, 80% { transform: rotate(-10deg); }
        }
        .ai-teaser-text-wrap {
            display: flex;
            flex-direction: column;
            min-width: 0;
            flex: 1;
        }
        .ai-teaser-title {
            font-size: 12px;
            font-weight: 700;
            color: #111827;
            line-height: 1.3;
        }
        .dark .ai-teaser-title {
            color: #f9fafb;
        }
        .ai-teaser-subtitle {
            font-size: 11px;
            color: #6b7280;
            line-height: 1.2;
        }
        .dark .ai-teaser-subtitle {
            color: #9ca3af;
        }
        .ai-teaser-close {
            background: transparent;
            border: none;
            color: #9ca3af;
            cursor: pointer;
            padding: 3px;
            border-radius: 9999px;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: background 0.15s, color 0.15s;
            margin-left: 2px;
        }
        .ai-teaser-close:hover {
            background: #f3f4f6;
            color: #374151;
        }
        .dark .ai-teaser-close:hover {
            background: #374151;
            color: #ffffff;
        }

        /* Close (Hide) Mini Badge on Floating Button */
        .ai-btn-wrap {
            position: fixed;
            width: 56px;
            height: 56px;
            z-index: 9999;
        }
        .ai-btn-hide-badge {
            position: absolute;
            top: -6px;
            left: -6px;
            width: 22px;
            height: 22px;
            border-radius: 9999px;
            background: #1f2937;
            color: #f9fafb;
            border: 2px solid #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            opacity: 0;
            transform: scale(0.85);
            transition: opacity 0.15s ease, transform 0.15s ease, background 0.15s ease;
            z-index: 10001;
            padding: 0;
            box-shadow: 0 2px 6px rgba(0,0,0,0.25);
        }
        .ai-btn-wrap:hover .ai-btn-hide-badge,
        .ai-btn-hide-badge:focus {
            opacity: 1;
            transform: scale(1);
        }
        .ai-btn-hide-badge:hover {
            background: #ef4444;
        }
        @media (hover: none) {
            .ai-btn-hide-badge {
                opacity: 0.9;
                transform: scale(1);
            }
        }

        /* Slim Restore Tab when Widget is Hidden */
        .ai-restore-tab {
            position: fixed;
            right: 0;
            bottom: 96px;
            z-index: 9998;
            background: var(--primary-600, #4f46e5);
            color: #ffffff;
            border: none;
            border-radius: 10px 0 0 10px;
            padding: 8px 7px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.04em;
            cursor: pointer;
            opacity: 0.6;
            box-shadow: -2px 4px 12px rgba(0, 0, 0, 0.15);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 3px;
            transition: opacity 0.15s ease, padding 0.15s ease;
        }
        .ai-restore-tab:hover {
            opacity: 1;
            padding-right: 11px;
        }

        .ai-quick-prompts {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 4px;
        }
        .ai-quick-chip {
            background: #eef2ff;
            color: #4338ca;
            border: 1px solid #c7d2fe;
            border-radius: 9999px;
            padding: 5px 10px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .ai-quick-chip:hover {
            background: #4f46e5;
            color: #ffffff;
            border-color: #4f46e5;
        }
        .dark .ai-quick-chip {
            background: rgba(99, 102, 241, 0.18);
            color: #c7d2fe;
            border-color: rgba(99, 102, 241, 0.35);
        }
        .dark .ai-quick-chip:hover {
            background: #4f46e5;
            color: #ffffff;
        }
    </style>

    <!-- Slim Edge Tab to Restore Widget When Hidden -->
    <button
        type="button"
        x-show="isWidgetHidden"
        x-cloak
        @click="restoreWidget()"
        class="ai-restore-tab"
        title="Tampilkan kembali Asisten AI"
    >
        <x-heroicon-o-sparkles style="width: 14px; height: 14px;" />
        <span>AI</span>
    </button>

    <!-- Floating Draggable Button Wrapper -->
    <div
        x-show="!isWidgetHidden"
        :style="buttonStyle"
        class="ai-btn-wrap"
    >
        @if(!$isOpen)
            <button
                type="button"
                @click.stop="hideWidget($wire)"
                class="ai-btn-hide-badge"
                title="Sembunyikan widget AI"
            >
                <x-heroicon-m-x-mark style="width: 12px; height: 12px;" />
            </button>
        @endif

        <button 
            type="button"
            @pointerdown="startDrag($event)"
            @click="handleClick($event, $wire)"
            :class="{ 'is-dragging': isDragging }"
            class="ai-chat-btn"
            style="position: relative; top: auto; left: auto; bottom: auto; right: auto;"
            title="Klik untuk membuka chat, tahan & geser untuk memindahkan posisi"
        >
            <!-- Subtle Pulse Ring (active when closed and idle) -->
            @if(!$isOpen)
                <span class="ai-pulse-ring" x-show="!isDragging"></span>
            @endif

            @if($isOpen)
                <x-heroicon-o-x-mark style="width: 28px; height: 28px;" />
            @else
                <x-heroicon-o-chat-bubble-left-ellipsis style="width: 28px; height: 28px;" />
                <span style="position: absolute; top: 0; right: 0; width: 12px; height: 12px; background-color: #ef4444; border: 2px solid white; border-radius: 9999px;"></span>
            @endif
        </button>
    </div>

    <!-- Floating Teaser Greeting Bubble -->
    @if(!$isOpen)
    <div 
        x-show="!isWidgetHidden && showTeaser && !isDragging"
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="opacity-0 transform scale-90 translate-y-2"
        x-transition:enter-end="opacity-100 transform scale-100 translate-y-0"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 transform scale-100 translate-y-0"
        x-transition:leave-end="opacity-0 transform scale-90 translate-y-2"
        :style="teaserStyle"
        @click="openFromTeaser($event, $wire)"
        class="ai-teaser-bubble"
        title="Klik untuk membuka obrolan AI"
    >
        <span class="ai-teaser-wave">👋</span>
        <div class="ai-teaser-text-wrap">
            <span class="ai-teaser-title">Hai! Mau tanya data?</span>
            <span class="ai-teaser-subtitle">Cek penjualan & stok toko</span>
        </div>
        <button 
            type="button" 
            class="ai-teaser-close" 
            @click.stop="dismissTeaser($event)"
            title="Tutup pesan"
        >
            <x-heroicon-m-x-mark style="width: 14px; height: 14px;" />
        </button>
    </div>
    @endif

    <!-- Chat Window Anchored to Button -->
    @if($isOpen)
    <style>
        .ai-chat-window {
            position: fixed; width: 380px; height: 500px; 
            background-color: white; border-radius: 16px; 
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); border: 1px solid #e5e7eb; 
            display: flex; flex-direction: column; overflow: hidden; z-index: 9999;
        }
        .dark .ai-chat-window { background-color: #111827; border-color: #374151; }
        .ai-chat-header {
            background-color: var(--primary-600, #4f46e5); padding: 12px 16px; 
            display: flex; align-items: center; justify-content: space-between; color: white;
            user-select: none;
        }
        .ai-chat-body {
            flex: 1; padding: 16px; overflow-y: auto; background-color: #f9fafb; 
            display: flex; flex-direction: column; gap: 12px;
        }
        .dark .ai-chat-body { background-color: #1f2937; }
        .ai-chat-bubble-user {
            background-color: var(--primary-600, #4f46e5); color: white; 
            padding: 10px 14px; border-radius: 16px; border-top-right-radius: 4px; 
            align-self: flex-end; max-width: 85%; font-size: 14px; line-height: 1.4;
        }
        .ai-chat-bubble-ai {
            background-color: white; color: #1f2937; 
            padding: 10px 14px; border-radius: 16px; border-top-left-radius: 4px; 
            align-self: flex-start; max-width: 90%; font-size: 14px; line-height: 1.4;
            border: 1px solid #e5e7eb; box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        }
        .dark .ai-chat-bubble-ai { background-color: #374151; color: #f3f4f6; border-color: #4b5563; }
        .ai-chat-input-area {
            padding: 12px; background-color: white; border-top: 1px solid #e5e7eb; 
            display: flex; gap: 8px;
        }
        .dark .ai-chat-input-area { background-color: #111827; border-color: #374151; }
        .ai-chat-input {
            flex: 1; border: 1px solid #d1d5db; border-radius: 9999px; padding: 8px 16px; 
            font-size: 14px; outline: none; background: #f9fafb; color: #111827;
        }
        .dark .ai-chat-input { background: #374151; border-color: #4b5563; color: white; }
        .ai-chat-input:focus { border-color: var(--primary-600, #4f46e5); }
        .ai-chat-submit {
            background-color: var(--primary-600, #4f46e5); color: white; 
            border: none; border-radius: 9999px; width: 38px; height: 38px; 
            display: flex; align-items: center; justify-content: center; cursor: pointer;
        }
        .ai-chat-submit:disabled { opacity: 0.5; cursor: not-allowed; }
        .ai-table { width: 100%; border-collapse: collapse; margin-top: 8px; font-size: 12px; }
        .ai-table th, .ai-table td { border: 1px solid #e5e7eb; padding: 6px; text-align: left; }
        .dark .ai-table th, .dark .ai-table td { border-color: #4b5563; }
    </style>
    <div class="ai-chat-window" x-show="!isWidgetHidden" :style="windowStyle">
        
        <!-- Header -->
        <div class="ai-chat-header">
            <div style="display: flex; align-items: center; gap: 8px;">
                <x-heroicon-o-sparkles style="width: 20px; height: 20px; color: white;" />
                <div>
                    <h3 style="margin: 0; font-size: 14px; font-weight: bold;">Asisten AI Toko</h3>
                    <p style="margin: 0; font-size: 10px; opacity: 0.85;">Tanya penjualan, laba, stok, PO, sidak SO</p>
                </div>
            </div>
            <div style="display: flex; align-items: center; gap: 4px;">
                <button wire:click="clearChat" style="background: rgba(255,255,255,0.15); border: none; color: white; cursor: pointer; padding: 4px 7px; border-radius: 6px; font-size: 11px; font-weight: 600;" title="Reset Obrolan">
                    Reset
                </button>
                <button type="button" @click="hideWidget($wire)" style="background: rgba(255,255,255,0.15); border: none; color: white; cursor: pointer; padding: 4px; border-radius: 6px; display: flex; align-items: center;" title="Sembunyikan Widget AI">
                    <x-heroicon-m-x-mark style="width: 16px; height: 16px;" />
                </button>
                <button wire:click="toggleChat" style="background: none; border: none; color: white; cursor: pointer; padding: 4px; display: flex; align-items: center;" title="Perkecil">
                    <x-heroicon-m-minus style="width: 18px; height: 18px;" />
                </button>
            </div>
        </div>

        <!-- Chat Area -->
        <div id="chatAiScrollArea" class="ai-chat-body">
            @foreach($chatHistory as $chat)
                @if($chat['role'] === 'user')
                    <div class="ai-chat-bubble-user">
                        {{ $chat['content'] }}
                    </div>
                @else
                    <div class="ai-chat-bubble-ai">
                        <div style="margin-bottom: 4px;">
                            {!! Str::markdown($chat['content']) !!}
                        </div>
                        @if(!empty($chat['data']))
                            <div style="overflow-x: auto;">
                                <table class="ai-table">
                                    <thead>
                                        <tr>
                                            @foreach(array_keys($chat['data'][0]) as $key)
                                                <th>{{ ucwords(str_replace('_', ' ', $key)) }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($chat['data'] as $row)
                                            <tr>
                                                @foreach($row as $val)
                                                    <td>{{ is_numeric($val) && strpos((string)$val, '.') === false ? number_format($val, 0, ',', '.') : $val }}</td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endif
            @endforeach

            @if(count($chatHistory) <= 1 && !$isLoading)
                <div class="ai-quick-prompts">
                    <button type="button" wire:click="askQuick('Berapa total omzet penjualan hari ini?')" class="ai-quick-chip">Omzet hari ini</button>
                    <button type="button" wire:click="askQuick('Tampilkan 10 produk terlaris bulan ini')" class="ai-quick-chip">Top 10 terlaris</button>
                    <button type="button" wire:click="askQuick('Barang apa saja yang stoknya menipis atau habis?')" class="ai-quick-chip">Stok menipis</button>
                    <button type="button" wire:click="askQuick('Berapa total laba kotor dan HPP bulan ini?')" class="ai-quick-chip">Laba kotor bulan ini</button>
                </div>
            @endif

            @if($isLoading)
                <div class="ai-chat-bubble-ai" style="display: flex; gap: 4px; padding: 12px;">
                    Menganalisa data...
                </div>
            @endif
        </div>

        <!-- Input Area -->
        <form wire:submit.prevent="ask" class="ai-chat-input-area">
            <input 
                type="text" 
                wire:model="question" 
                placeholder="Ketik pertanyaan Anda..." 
                class="ai-chat-input"
                autocomplete="off"
                @if($isLoading) disabled @endif
            >
            <button type="submit" class="ai-chat-submit" @if($isLoading) disabled @endif>
                <x-heroicon-m-paper-airplane style="width: 18px; height: 18px; margin-left: 2px;" />
            </button>
        </form>

        <!-- Footer -->
        <div style="text-align: center; font-size: 10px; color: #9ca3af; background-color: white; padding-bottom: 8px;" class="dark:bg-gray-900">
            Dikembangkan oleh <strong>Amnal</strong>
        </div>
    </div>
    @endif

    <script>
        window.aiDraggableWidget = window.aiDraggableWidget || function() {
            return {
                x: typeof window !== 'undefined' ? Math.max(16, window.innerWidth - 80) : 0,
                y: typeof window !== 'undefined' ? Math.max(16, window.innerHeight - 150) : 0,
                isDragging: false,
                hasMoved: false,
                dragStartX: 0,
                dragStartY: 0,
                initialX: 0,
                initialY: 0,
                showTeaser: false,
                isWidgetHidden: false,
                teaserTimer: null,
                autoDismissTimer: null,

                init() {
                    try {
                        this.isWidgetHidden = localStorage.getItem('ai_chat_widget_hidden') === '1';
                    } catch (e) {}

                    const btnSize = 56;
                    const pad = 16;
                    let posX = Math.max(pad, window.innerWidth - btnSize - 24);
                    let posY = Math.max(pad, window.innerHeight - 150);

                    try {
                        const saved = localStorage.getItem('ai_chat_btn_pos');
                        if (saved) {
                            const parsed = JSON.parse(saved);
                            if (typeof parsed.x === 'number' && typeof parsed.y === 'number') {
                                posX = parsed.x;
                                posY = parsed.y;
                            }
                        }
                    } catch (e) {}

                    const maxX = Math.max(pad, window.innerWidth - btnSize - pad);
                    const maxY = Math.max(pad, window.innerHeight - btnSize - pad);
                    this.x = Math.min(Math.max(pad, posX), maxX);
                    this.y = Math.min(Math.max(pad, posY), maxY);

                    // Show greeting teaser after 2.5s delay if not dismissed or hidden
                    try {
                        const dismissed = sessionStorage.getItem('ai_teaser_dismissed');
                        if (!dismissed && !this.isWidgetHidden) {
                            this.teaserTimer = setTimeout(() => {
                                if (this.isWidgetHidden) return;
                                this.showTeaser = true;
                                // Auto-dismiss after 10 seconds of being visible
                                this.autoDismissTimer = setTimeout(() => {
                                    this.showTeaser = false;
                                }, 10000);
                            }, 2500);
                        }
                    } catch (e) {}
                },

                hideWidget(wire) {
                    this.dismissTeaser();
                    this.isWidgetHidden = true;
                    try {
                        localStorage.setItem('ai_chat_widget_hidden', '1');
                    } catch (e) {}
                    if (wire && typeof wire.closeChat === 'function') {
                        wire.closeChat();
                    } else if (this.$wire && typeof this.$wire.closeChat === 'function') {
                        this.$wire.closeChat();
                    }
                },

                restoreWidget() {
                    this.isWidgetHidden = false;
                    try {
                        localStorage.removeItem('ai_chat_widget_hidden');
                    } catch (e) {}
                },

                destroy() {
                    if (this.teaserTimer) clearTimeout(this.teaserTimer);
                    if (this.autoDismissTimer) clearTimeout(this.autoDismissTimer);
                },

                dismissTeaser(e) {
                    if (e) {
                        e.preventDefault();
                        e.stopPropagation();
                    }
                    this.showTeaser = false;
                    if (this.teaserTimer) clearTimeout(this.teaserTimer);
                    if (this.autoDismissTimer) clearTimeout(this.autoDismissTimer);
                    try {
                        sessionStorage.setItem('ai_teaser_dismissed', '1');
                    } catch (e) {}
                },

                openFromTeaser(e, wire) {
                    this.dismissTeaser(e);
                    if (wire && typeof wire.toggleChat === 'function') {
                        wire.toggleChat();
                    } else if (this.$wire && typeof this.$wire.toggleChat === 'function') {
                        this.$wire.toggleChat();
                    }
                },

                onResize() {
                    const btnSize = 56;
                    const pad = 16;
                    const maxX = Math.max(pad, window.innerWidth - btnSize - pad);
                    const maxY = Math.max(pad, window.innerHeight - btnSize - pad);
                    this.x = Math.min(Math.max(pad, this.x), maxX);
                    this.y = Math.min(Math.max(pad, this.y), maxY);
                },

                startDrag(e) {
                    if (e.pointerType === 'mouse' && e.button !== 0) return;
                    this.isDragging = true;
                    this.hasMoved = false;
                    this.dragStartX = e.clientX;
                    this.dragStartY = e.clientY;
                    this.initialX = this.x;
                    this.initialY = this.y;
                },

                onDrag(e) {
                    if (!this.isDragging) return;
                    const dx = e.clientX - this.dragStartX;
                    const dy = e.clientY - this.dragStartY;

                    if (!this.hasMoved && Math.hypot(dx, dy) > 5) {
                        this.hasMoved = true;
                    }

                    if (this.hasMoved) {
                        const btnSize = 56;
                        const pad = 12;
                        const maxX = Math.max(pad, window.innerWidth - btnSize - pad);
                        const maxY = Math.max(pad, window.innerHeight - btnSize - pad);
                        this.x = Math.min(Math.max(pad, this.initialX + dx), maxX);
                        this.y = Math.min(Math.max(pad, this.initialY + dy), maxY);
                    }
                },

                stopDrag(e) {
                    if (!this.isDragging) return;
                    this.isDragging = false;
                    if (this.hasMoved) {
                        try {
                            localStorage.setItem('ai_chat_btn_pos', JSON.stringify({ x: this.x, y: this.y }));
                        } catch (e) {}
                        setTimeout(() => {
                            this.hasMoved = false;
                        }, 120);
                    }
                },

                handleClick(e, wire) {
                    this.dismissTeaser(e);
                    if (this.hasMoved) {
                        e.preventDefault();
                        e.stopPropagation();
                        return;
                    }
                    if (wire && typeof wire.toggleChat === 'function') {
                        wire.toggleChat();
                    } else if (this.$wire && typeof this.$wire.toggleChat === 'function') {
                        this.$wire.toggleChat();
                    }
                },

                get buttonStyle() {
                    return `position: fixed; left: ${this.x}px; top: ${this.y}px; bottom: auto; right: auto;`;
                },

                get teaserStyle() {
                    const bubbleWidth = 224;
                    const bubbleHeight = 48;

                    let left;
                    if (this.x + 28 > window.innerWidth / 2) {
                        left = this.x - bubbleWidth - 10;
                    } else {
                        left = this.x + 56 + 10;
                    }
                    left = Math.max(12, Math.min(window.innerWidth - bubbleWidth - 12, left));

                    let top = this.y + 28 - (bubbleHeight / 2);
                    top = Math.max(12, Math.min(window.innerHeight - bubbleHeight - 12, top));

                    return `position: fixed; left: ${left}px; top: ${top}px; width: ${bubbleWidth}px; z-index: 9998;`;
                },

                get windowStyle() {
                    const winWidth = Math.min(380, window.innerWidth - 24);
                    const winHeight = Math.min(500, window.innerHeight - 80);

                    let left;
                    if (this.x + 28 > window.innerWidth / 2) {
                        left = (this.x + 56) - winWidth;
                    } else {
                        left = this.x;
                    }
                    left = Math.max(12, Math.min(window.innerWidth - winWidth - 12, left));

                    let top;
                    if (this.y - winHeight - 12 >= 12) {
                        top = this.y - winHeight - 12;
                    } else if (this.y + 56 + 12 + winHeight <= window.innerHeight - 12) {
                        top = this.y + 56 + 12;
                    } else {
                        top = Math.max(12, Math.min(window.innerHeight - winHeight - 12, this.y - winHeight - 12));
                    }

                    return `position: fixed; left: ${left}px; top: ${top}px; width: ${winWidth}px; height: ${winHeight}px; bottom: auto; right: auto; z-index: 9999;`;
                }
            };
        };

        document.addEventListener('livewire:initialized', () => {
            @this.on('chat-updated', () => {
                setTimeout(() => {
                    const scrollArea = document.getElementById('chatAiScrollArea');
                    if(scrollArea) {
                        scrollArea.scrollTop = scrollArea.scrollHeight;
                    }
                }, 100);
            });
        });
    </script>
</div>
