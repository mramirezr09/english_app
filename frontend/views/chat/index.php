<?php
/** @var array|null $session */
/** @var array $messages */
/** @var array $stats */
/** @var array $ollama */

$h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES);

$sourceLinks = static function (array $sources) use ($h): string {
    $parts = [];
    foreach ($sources as $source) {
        if (!is_array($source) || empty($source['id'])) {
            continue;
        }
        $label = (string) ($source['title'] ?? ('Leccion #' . (int) $source['id']));
        $parts[] = '<a href="/lessons/' . (int) $source['id'] . '">' . $h($label) . '</a>';
    }
    return implode(' &middot; ', $parts);
};

$suggestions = [
    'Cual es la diferencia entre make y do?',
    'Cuando se usa el present perfect?',
    'Explicame la diferencia entre some y any',
    'Que vocabulario de viajes vimos en clase?',
];
?>
<a href="/" style="text-decoration: none; color: #3498db;">&larr; Volver al indice</a>
<h1>&#128104;&#8205;&#127979; Profesor de Ingl&eacute;s</h1>
<p class="chat-intro">
    Pregunta lo que quieras sobre <strong>todas tus lecciones</strong>. El profesor busca en las
    transcripciones y explicaciones y te responde con enlaces a las lecciones relacionadas.
</p>
<p class="chat-stats">
    Lecciones indexadas: <strong><?php echo (int) $stats['lessons']; ?></strong> &middot;
    Fragmentos: <strong><?php echo (int) $stats['chunks']; ?></strong> &middot;
    Con embeddings: <strong><?php echo (int) $stats['embedded']; ?></strong>
    <?php if (!$ollama['ok']): ?>
        <br><span class="error">Ollama no responde en <?php echo $h($ollama['url']); ?>:
        busqueda solo por palabras clave.</span>
    <?php elseif (!$ollama['installed']): ?>
        <br><span class="error">Falta el modelo de embeddings
        <code><?php echo $h($ollama['model']); ?></code> (ejecuta
        <code>ollama pull <?php echo $h($ollama['model']); ?></code>).</span>
    <?php endif; ?>
</p>

<?php if ((int) $stats['chunks'] === 0): ?>
    <div class="chat-warning">
        Todavia no hay lecciones indexadas. Ve a <a href="/sync">Sincronizacion</a>,
        pulsa <strong>Indexar para el chat</strong> y vuelve aqui.
    </div>
<?php endif; ?>

<div id="chat-app" data-session-id="<?php echo $session !== null ? (int) $session['id'] : 0; ?>">
    <div class="actions">
        <button class="btn" style="background:#34495e" type="button" onclick="newConversation()">
            Nueva conversacion
        </button>
    </div>

    <div class="chat-messages" id="chat-messages">
        <?php if ($messages === []): ?>
            <div class="chat-bubble assistant">
                <div class="markdown">
                    <p>Hola, soy tu profesor. Puedo explicarte cualquier tema de tus lecciones,
                       corregir tus frases o darte ejemplos. &iquest;Qu&eacute; quieres repasar hoy?</p>
                </div>
            </div>
        <?php endif; ?>

        <?php foreach ($messages as $message): ?>
            <?php $isUser = ($message['role'] ?? '') === 'user'; ?>
            <div class="chat-bubble <?php echo $isUser ? 'user' : 'assistant'; ?>">
                <?php if ($isUser): ?>
                    <div class="chat-text"><?php echo nl2br($h($message['content'] ?? '')); ?></div>
                <?php else: ?>
                    <div class="markdown"><?php echo (string) ($message['content_html'] ?? ''); ?></div>
                    <?php if (!empty($message['sources'])): ?>
                        <div class="chat-sources">
                            Lecciones relacionadas: <?php echo $sourceLinks((array) $message['sources']); ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="chat-suggestions" id="chat-suggestions">
        <?php foreach ($suggestions as $suggestion): ?>
            <button type="button" class="chat-suggestion" onclick="useSuggestion(this)"><?php echo $h($suggestion); ?></button>
        <?php endforeach; ?>
    </div>

    <form id="chat-form" class="chat-row" onsubmit="return sendMessage(event)">
        <textarea id="chat-input" class="form-control" rows="2"
                  placeholder="Escribe tu pregunta sobre las lecciones..."></textarea>
        <button class="btn" id="chat-send" type="submit">Enviar</button>
    </form>
    <p class="chat-hint">Enter envia &middot; Shift+Enter hace un salto de linea. La respuesta puede tardar unos segundos.</p>
</div>
<script src="/assets/js/chat.js"></script>
