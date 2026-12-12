const chatApp = document.getElementById('chat-app');
const messagesEl = document.getElementById('chat-messages');
const inputEl = document.getElementById('chat-input');
const sendBtn = document.getElementById('chat-send');

let sessionId = chatApp ? Number(chatApp.dataset.sessionId || 0) : 0;
let sending = false;

function scrollBottom() {
    if (messagesEl) {
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function addBubble(role, content, isHtml) {
    const div = document.createElement('div');
    div.className = 'chat-bubble ' + role;
    if (role === 'user') {
        div.innerHTML = '<div class="chat-text">' + escapeHtml(content).replace(/\n/g, '<br>') + '</div>';
    } else {
        div.innerHTML = '<div class="markdown">'
            + (isHtml ? content : '<p>' + escapeHtml(content) + '</p>')
            + '</div>';
    }
    messagesEl.appendChild(div);
    scrollBottom();
    return div;
}

function renderSources(sources) {
    if (!Array.isArray(sources) || sources.length === 0) {
        return '';
    }
    const links = sources.map((source) => {
        const id = Number(source.id || 0);
        if (!id) {
            return '';
        }
        return '<a href="/lessons/' + id + '">' + escapeHtml(source.title || ('Leccion #' + id)) + '</a>';
    }).filter(Boolean);

    return links.length > 0
        ? '<div class="chat-sources">Lecciones relacionadas: ' + links.join(' &middot; ') + '</div>'
        : '';
}

function useSuggestion(button) {
    if (!inputEl) {
        return;
    }
    inputEl.value = button.textContent.trim();
    inputEl.focus();
}

async function sendMessage(event) {
    if (event) {
        event.preventDefault();
    }
    if (sending || !inputEl || !messagesEl) {
        return false;
    }

    const message = inputEl.value.trim();
    if (message === '') {
        return false;
    }

    sending = true;
    if (sendBtn) {
        sendBtn.disabled = true;
    }

    addBubble('user', message, false);
    inputEl.value = '';
    const pending = addBubble('assistant', '<p class="chat-pending">Pensando...</p>', true);

    try {
        const res = await fetch('/api/chat', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ message: message, session_id: sessionId }),
        });
        const data = await res.json();

        if (data.session_id) {
            sessionId = Number(data.session_id);
        }

        const bubble = pending.querySelector('.markdown');
        if (data.ok) {
            bubble.innerHTML = data.response_html + renderSources(data.sources);
        } else {
            bubble.innerHTML = '<p class="error">' + escapeHtml(data.error || 'No se pudo obtener respuesta.') + '</p>';
        }
    } catch (e) {
        const bubble = pending.querySelector('.markdown');
        if (bubble) {
            bubble.innerHTML = '<p class="error">Error de conexion con el profesor.</p>';
        }
    } finally {
        sending = false;
        if (sendBtn) {
            sendBtn.disabled = false;
        }
        scrollBottom();
    }

    return false;
}

async function newConversation() {
    if (sending || !messagesEl) {
        return;
    }

    try {
        const res = await fetch('/api/chat/session', { method: 'POST' });
        const data = await res.json();
        sessionId = Number(data.session_id || 0);
        messagesEl.innerHTML = '<div class="chat-bubble assistant"><div class="markdown">'
            + '<p>Nueva conversacion. &iquest;Que quieres repasar?</p></div></div>';
        if (inputEl) {
            inputEl.focus();
        }
    } catch (e) {
        alert('No se pudo iniciar una conversacion nueva.');
    }
}

if (inputEl) {
    inputEl.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            sendMessage();
        }
    });
}

scrollBottom();
