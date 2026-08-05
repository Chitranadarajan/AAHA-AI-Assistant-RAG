(() => {
    'use strict';

    const API = {
        chat: './api/chat.php',
        history: './api/history.php',
        health: './api/health.php'
    };
    const STORAGE_KEY = 'aaha_rag_session_v1';
    const MAX_CHARACTERS = 2000;

    const elements = {
        form: document.getElementById('chat-form'),
        input: document.getElementById('chat-input'),
        send: document.getElementById('send-button'),
        attach: document.getElementById('attach-button'),
        fileInput: document.getElementById('file-input'),
        filePreviewStrip: document.getElementById('file-preview-strip'),
        attachedFileName: document.getElementById('attached-file-name'),
        removeFile: document.getElementById('remove-file-button'),
        newChat: document.getElementById('new-chat-button'),
        closeChat: document.getElementById('close-chat-button'),
        messages: document.getElementById('message-list'),
        suggestions: document.getElementById('suggestions'),
        characterCount: document.getElementById('character-count'),
        systemDot: document.getElementById('system-dot'),
        systemLabel: document.getElementById('system-label'),
        headerStatusDot: document.getElementById('header-status-dot'),
        headerStatusText: document.getElementById('header-status-text'),
        year: document.getElementById('copyright-year'),
        launcher: document.getElementById('chatbot-launcher'),
        assistantMark: document.querySelector('.assistant-mark')
    };

    const state = {
        sessionId: loadSessionId(),
        userName: loadUserName(),
        awaitingGreeting: true,
        awaitingName: false,
        busy: false,
        controller: null,
        attachedFile: null
    };

    function isValidSessionId(value) {
        return /^sess_[A-Za-z0-9_-]{32}\.[A-Za-z0-9_-]{43}$/.test(value);
    }

    function loadSessionId() {
        try {
            const stored = window.localStorage.getItem(STORAGE_KEY) || '';
            if (isValidSessionId(stored)) {
                return stored;
            }
        } catch (error) {
            // Private browsing can disable storage; an in-memory session still works.
        }
        return '';
    }

    function loadUserName() {
        try {
            return window.localStorage.getItem(NAME_STORAGE_KEY) || '';
        } catch (error) {
            return '';
        }
    }

    function saveSessionId(sessionId) {
        state.sessionId = sessionId;
        try {
            if (sessionId === '') {
                window.localStorage.removeItem(STORAGE_KEY);
            } else {
                window.localStorage.setItem(STORAGE_KEY, sessionId);
            }
        } catch (error) {
            // The current tab can continue without persistent browser storage.
        }
    }

    function saveUserName(userName) {
        state.userName = userName;
        try {
            if (userName === '') {
                window.localStorage.removeItem(NAME_STORAGE_KEY);
            } else {
                window.localStorage.setItem(NAME_STORAGE_KEY, userName);
            }
        } catch (error) {
            // In-memory fallback
        }
    }

    function isGreetingText(text) {
        const clean = text.toLowerCase().trim();
        return /^(hi+|hello+|hey+|hie+|hiya+|hlo+|hllo+|greetings|sup|good\s*morning|good\s*afternoon|good\s*evening)$/i.test(clean);
    }

    function isKnowledgeQuestion(text) {
        return /\b(what|where|who|how|when|why|is|are|can|do|does|tell|show|list|service|services|founder|tech|technology|location|office|contact|email|phone|address|industry|industries|price|cost|development|software|app|mobile|cloud|ai|rag|iot|qa|blockchain|open source|about|info|details|help)\b|\?/i.test(text);
    }

    function extractName(input) {
        let clean = input.trim();
        if (isGreetingText(clean) || isKnowledgeQuestion(clean)) {
            return '';
        }
        clean = clean.replace(/^(my name is|i am|i'm|call me|this is|name is|it's|its)\s+/i, '');
        clean = clean.replace(/[.,!?;:]/g, '').trim();
        if (!clean || clean.length > 40 || isGreetingText(clean)) {
            return '';
        }
        return clean.split(/\s+/).map((word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase()).join(' ');
    }

    function welcomeMessage() {
        if (state.userName) {
            state.awaitingGreeting = false;
            state.awaitingName = false;
            appendMessage('assistant', 'Hello! Welcome to AAHA Solutions.');
            appendMessage('assistant', `Hi ${state.userName}, how can I help you today?`);
        } else {
            state.awaitingGreeting = true;
            state.awaitingName = false;
            appendMessage('assistant', 'Hello! Welcome to AAHA Solutions.');
        }
    }

    function appendMessage(role, text, options = {}) {
        const article = document.createElement('article');
        article.className = `message message-${role}`;

        const avatar = document.createElement('div');
        avatar.className = 'message-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        if (role === 'assistant') {
            avatar.innerHTML = `<img src="assets/ai-chat-icon.svg" alt="AAHA Assistant">`;
        } else {
            avatar.innerHTML = `<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>`;
        }

        const body = document.createElement('div');
        body.className = 'message-body';

        const label = document.createElement('div');
        label.className = 'message-label';
        label.textContent = role === 'assistant' ? 'AAHA Assistant' : 'You';

        const bubble = document.createElement('div');
        bubble.className = 'message-bubble';
        const cleanText = role === 'assistant' ? String(text).replace(/\*/g, '') : String(text);
        bubble.textContent = cleanText;

        body.append(label, bubble);

        article.append(avatar, body);
        elements.messages.append(article);
        scrollMessages();
        return article;
    }

    function createSourceDisclosure(sources, retrieval) {
        return document.createDocumentFragment();
    }

    function showTyping() {
        const article = document.createElement('article');
        article.className = 'message message-assistant typing-message';
        article.setAttribute('aria-label', 'AAHA Assistant is preparing an answer');

        const avatar = document.createElement('div');
        avatar.className = 'message-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = 'A';

        const body = document.createElement('div');
        body.className = 'message-body';

        const label = document.createElement('div');
        label.className = 'message-label';
        label.textContent = 'Thinking...';

        const bubble = document.createElement('div');
        bubble.className = 'message-bubble typing-bubble';
        for (let index = 0; index < 3; index += 1) {
            const dot = document.createElement('span');
            dot.setAttribute('aria-hidden', 'true');
            bubble.append(dot);
        }

        body.append(label, bubble);
        article.append(avatar, body);
        elements.messages.append(article);
        scrollMessages();
        return article;
    }

    function scrollMessages() {
        window.requestAnimationFrame(() => {
            elements.messages.scrollTo({
                top: elements.messages.scrollHeight,
                behavior: 'smooth'
            });
        });
    }

    function clearAttachedFile() {
        state.attachedFile = null;
        if (elements.fileInput) {
            elements.fileInput.value = '';
        }
        if (elements.attachedFileName) {
            elements.attachedFileName.textContent = '';
        }
        if (elements.filePreviewStrip) {
            elements.filePreviewStrip.classList.add('is-hidden');
        }
    }

    function setBusy(busy) {
        state.busy = busy;
        if (elements.input) {
            elements.input.disabled = busy;
        }
        if (elements.attach) {
            elements.attach.disabled = busy;
        }
        if (elements.newChat) {
            elements.newChat.disabled = busy;
        }
        if (elements.send) {
            elements.send.classList.toggle('is-stopping', busy);
            elements.send.setAttribute('aria-label', busy ? 'Stop response' : 'Send message');
        }
    }

    function updateCharacterCount() {
        const length = elements.input.value.length;
        elements.characterCount.textContent = `${length} / ${MAX_CHARACTERS}`;
        elements.characterCount.classList.toggle('near-limit', length > MAX_CHARACTERS * 0.85);
        resizeTextarea();
    }

    function resizeTextarea() {
        elements.input.style.height = 'auto';
        elements.input.style.height = `${Math.min(elements.input.scrollHeight, 132)}px`;
    }

    async function parseResponse(response) {
        let payload;
        try {
            payload = await response.json();
        } catch (error) {
            throw new Error('The server returned an unreadable response.');
        }

        if (!response.ok || payload.status === 'error') {
            const error = new Error(
                payload.message || 'The assistant could not complete that request.'
            );
            error.httpStatus = response.status;
            throw error;
        }
        return payload;
    }

    async function submitQuestion(question) {
        let message = question.trim();
        const attachedFile = state.attachedFile;

        if (!message && !attachedFile) {
            return;
        }

        if (state.busy) {
            return;
        }

        const isQuestion = isKnowledgeQuestion(message);
        const isGreeting = isGreetingText(message);
        const nameCandidate = extractName(message);

        if (!state.userName) {
            if (isGreeting || state.awaitingGreeting) {
                state.awaitingGreeting = false;
                state.awaitingName = true;
                clearAttachedFile();
                appendMessage('user', message);
                elements.input.value = '';
                updateCharacterCount();
                appendMessage('assistant', 'May I know your name?');
                return;
            }

            if (nameCandidate !== '' && !isQuestion) {
                saveUserName(nameCandidate);
                state.awaitingGreeting = false;
                state.awaitingName = false;
                clearAttachedFile();
                appendMessage('user', message);
                elements.input.value = '';
                updateCharacterCount();
                appendMessage('assistant', `Hi ${nameCandidate}, how can I help you today?`);
                if (elements.suggestions) {
                    elements.suggestions.classList.remove('is-hidden');
                }
                return;
            }
        }

        if (attachedFile) {
            let fileText = '';
            try {
                if (attachedFile.type.startsWith('text/') || attachedFile.name.match(/\.(txt|md|csv|json)$/i)) {
                    fileText = await attachedFile.text();
                }
            } catch (error) {
                // Ignore file read errors gracefully
            }

            if (fileText) {
                const truncatedText = fileText.length > 1500 ? fileText.substring(0, 1500) + '...' : fileText;
                message = message
                    ? `${message}\n\n[Attached Document: ${attachedFile.name}]\n${truncatedText}`
                    : `[Attached Document: ${attachedFile.name}]\n${truncatedText}`;
            } else if (!message) {
                message = `[Attached Document: ${attachedFile.name}]`;
            }
        }

        clearAttachedFile();
        appendMessage('user', message);
        elements.input.value = '';
        updateCharacterCount();
        elements.suggestions.classList.add('is-hidden');

        setBusy(true);
        state.controller = new AbortController();
        const typing = showTyping();

        try {
            const response = await fetch(API.chat, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    message,
                    session_id: state.sessionId,
                    user_name: state.userName
                }),
                signal: state.controller.signal,
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const payload = await parseResponse(response);

            if (!isValidSessionId(payload.session_id) || typeof payload.message !== 'string') {
                throw new Error('The server returned an invalid chat response.');
            }
            saveSessionId(payload.session_id);

            typing.remove();
            appendMessage('assistant', payload.message, {
                sources: payload.sources,
                retrieval: payload.meta && payload.meta.retrieval
            });
            if (elements.suggestions) {
                elements.suggestions.classList.remove('is-hidden');
            }
        } catch (error) {
            typing.remove();
            if (error.name !== 'AbortError') {
                appendMessage(
                    'assistant',
                    error.message || 'The assistant is temporarily unavailable. Please try again.'
                );
            }
            if (elements.suggestions) {
                elements.suggestions.classList.remove('is-hidden');
            }
        } finally {
            state.controller = null;
            setBusy(false);
            elements.input.focus();
        }
    }

    async function loadHistory() {
        saveSessionId('');
        saveUserName('');
        state.awaitingName = true;
        elements.messages.replaceChildren();
        if (elements.suggestions) {
            elements.suggestions.classList.remove('is-hidden');
        }
        welcomeMessage();
    }

    function setSystemState(kind, label) {
        if (elements.systemDot) elements.systemDot.className = `system-dot ${kind}`;
        if (elements.systemLabel) elements.systemLabel.textContent = label;
        if (elements.headerStatusDot) elements.headerStatusDot.className = `status-indicator-dot ${kind}`;
        if (elements.headerStatusText) {
            if (kind === 'ready') elements.headerStatusText.textContent = 'Online';
            else if (kind === 'checking') elements.headerStatusText.textContent = 'Checking...';
            else elements.headerStatusText.textContent = 'Offline';
        }
    }

    async function checkHealth() {
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 6000);

        try {
            const response = await fetch(API.health, {
                headers: { 'Accept': 'application/json' },
                signal: controller.signal,
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const payload = await response.json();
            if (response.ok && payload.status === 'ready') {
                setSystemState('ready', 'Local AI ready');
            } else {
                setSystemState('warning', 'Setup required');
            }
        } catch (error) {
            setSystemState('offline', 'Backend offline');
        } finally {
            window.clearTimeout(timeout);
        }
    }

    async function startNewChat() {
        if (state.busy) {
            return;
        }

        const previousSession = state.sessionId;
        saveSessionId('');
        saveUserName('');
        elements.messages.replaceChildren();
        if (elements.suggestions) {
            elements.suggestions.classList.remove('is-hidden');
        }
        welcomeMessage();
        elements.input.focus();

        if (!previousSession) {
            return;
        }

        try {
            await fetch(API.history, {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ session_id: previousSession }),
                credentials: 'same-origin',
                cache: 'no-store'
            });
        } catch (error) {
            // The new local session is already active even if cleanup is unavailable.
        }
    }

    elements.form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (state.busy && state.controller) {
            state.controller.abort();
            return;
        }
        submitQuestion(elements.input.value);
    });

    elements.input.addEventListener('input', updateCharacterCount);
    elements.input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            if (!state.busy) {
                elements.form.requestSubmit();
            }
        }
    });

    elements.suggestions.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-question]');
        if (button && !state.busy) {
            submitQuestion(button.dataset.question || '');
        }
    });

    if (elements.attach && elements.fileInput) {
        elements.attach.addEventListener('click', () => {
            if (!state.busy) {
                elements.fileInput.click();
            }
        });

        elements.fileInput.addEventListener('change', () => {
            const file = elements.fileInput.files && elements.fileInput.files[0];
            if (file) {
                state.attachedFile = file;
                if (elements.attachedFileName) {
                    elements.attachedFileName.textContent = file.name;
                }
                if (elements.filePreviewStrip) {
                    elements.filePreviewStrip.classList.remove('is-hidden');
                }
                elements.input.focus();
            } else {
                clearAttachedFile();
            }
        });
    }

    function toggleChatbotWindow() {
        const chatCard = document.querySelector('.chat-card');
        if (!chatCard) {
            return;
        }

        const isClosed = chatCard.classList.contains('is-closed');
        if (isClosed) {
            chatCard.classList.remove('is-closed');
            chatCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            chatCard.classList.remove('is-active-focus');
            void chatCard.offsetWidth;
            chatCard.classList.add('is-active-focus');
            if (elements.input && !state.busy) {
                elements.input.focus();
            }
            if (elements.launcher) {
                elements.launcher.setAttribute('aria-expanded', 'true');
            }
        } else {
            chatCard.classList.add('is-closed');
            if (elements.launcher) {
                elements.launcher.setAttribute('aria-expanded', 'false');
            }
        }
    }

    function openChatbotWindow() {
        const chatCard = document.querySelector('.chat-card');
        if (chatCard) {
            chatCard.classList.remove('is-closed');
            chatCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            chatCard.classList.remove('is-active-focus');
            void chatCard.offsetWidth;
            chatCard.classList.add('is-active-focus');
        }
        if (elements.input && !state.busy) {
            elements.input.focus();
        }
        if (elements.launcher) {
            elements.launcher.setAttribute('aria-expanded', 'true');
        }
    }

    function closeChatbotWindow() {
        const chatCard = document.querySelector('.chat-card');
        if (chatCard) {
            chatCard.classList.add('is-closed');
        }
        if (elements.launcher) {
            elements.launcher.setAttribute('aria-expanded', 'false');
        }
    }

    if (elements.launcher) {
        elements.launcher.addEventListener('click', toggleChatbotWindow);
    }

    if (elements.closeChat) {
        elements.closeChat.addEventListener('click', closeChatbotWindow);
    }

    if (elements.assistantMark) {
        elements.assistantMark.addEventListener('click', openChatbotWindow);
        elements.assistantMark.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openChatbotWindow();
            }
        });
    }

    if (elements.removeFile) {
        elements.removeFile.addEventListener('click', clearAttachedFile);
    }

    if (elements.newChat) {
        elements.newChat.addEventListener('click', startNewChat);
    }

    elements.year.textContent = String(new Date().getFullYear());
    updateCharacterCount();
    Promise.allSettled([loadHistory(), checkHealth()]);
})();
