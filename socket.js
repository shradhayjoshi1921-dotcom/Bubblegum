/* ============================================================
   BUBBLEGUM CHAT — WEBSOCKET CLIENT
   ------------------------------------------------------------
   Handles:
   - WebSocket connection
   - Authentication
   - Reconnection
   - Conversation joining
   - Real-time messages
   - Typing indicators
   - Online connection state
   - Heartbeat
   ============================================================ */

(function () {

    'use strict';


    /* ========================================================
       CONFIGURATION
    ======================================================== */

    const SOCKET_URL = 'ws://localhost:8765';

    const MAX_RECONNECT_ATTEMPTS = 20;

    const INITIAL_RECONNECT_DELAY = 1000;

    const MAX_RECONNECT_DELAY = 15000;


    /* ========================================================
       STATE
    ======================================================== */

    let socket = null;

    let reconnectAttempts = 0;

    let reconnectTimer = null;

    let heartbeatTimer = null;

    let intentionallyClosed = false;

    let currentConversationId = null;

    let currentUserId = null;


    /* ========================================================
       EVENTS
    ======================================================== */

    const events = {};


    /**
     * Register event listener.
     */
    function on(eventName, callback) {

        if (!events[eventName]) {
            events[eventName] = [];
        }

        events[eventName].push(callback);
    }


    /**
     * Remove event listener.
     */
    function off(eventName, callback) {

        if (!events[eventName]) {
            return;
        }

        events[eventName] =
            events[eventName].filter(
                handler => handler !== callback
            );
    }


    /**
     * Trigger event.
     */
    function emit(eventName, data) {

        if (!events[eventName]) {
            return;
        }

        events[eventName].forEach(
            callback => {

                try {

                    callback(data);

                } catch (error) {

                    console.error(
                        `Bubblegum event error [${eventName}]`,
                        error
                    );

                }

            }
        );
    }


    /* ========================================================
       GET CURRENT USER
       ======================================================== */

    function detectUser() {

        const messages =
            document.getElementById('messages');

        if (!messages) {
            return;
        }

        currentUserId =
            Number(
                messages.dataset.userId || 0
            );

        currentConversationId =
            Number(
                messages.dataset.conversationId || 0
            );


        console.log(
            'Bubblegum user:',
            currentUserId
        );

        console.log(
            'Bubblegum conversation:',
            currentConversationId
        );
    }


    /* ========================================================
       CONNECT
       ======================================================== */

    function connect() {

        detectUser();


        if (!currentUserId) {

            console.warn(
                'Bubblegum WebSocket: No user ID found.'
            );

            return;
        }


        if (
            socket &&
            (
                socket.readyState ===
                WebSocket.OPEN ||

                socket.readyState ===
                WebSocket.CONNECTING
            )
        ) {

            return;
        }


        intentionallyClosed = false;


        console.log(
            'Bubblegum WebSocket: connecting...'
        );


        try {

            socket =
                new WebSocket(
                    SOCKET_URL
                );

        } catch (error) {

            console.error(
                'Bubblegum WebSocket creation failed:',
                error
            );

            scheduleReconnect();

            return;
        }


        /* ====================================================
           OPEN
           ==================================================== */

        socket.addEventListener(
            'open',
            handleOpen
        );


        /* ====================================================
           MESSAGE
           ==================================================== */

        socket.addEventListener(
            'message',
            handleMessage
        );


        /* ====================================================
           ERROR
           ==================================================== */

        socket.addEventListener(
            'error',
            handleError
        );


        /* ====================================================
           CLOSE
           ==================================================== */

        socket.addEventListener(
            'close',
            handleClose
        );
    }


    /* ========================================================
       CONNECTION OPEN
       ======================================================== */

    function handleOpen() {

        console.log(
            '🟢 Bubblegum WebSocket connected.'
        );


        reconnectAttempts = 0;


        emit(
            'connected'
        );


        /* ----------------------------------------------------
           AUTHENTICATION
           ---------------------------------------------------- */

        send({
            type: 'auth',
            user_id: currentUserId
        });


        startHeartbeat();
    }


    /* ========================================================
       CONNECTION ERROR
       ======================================================== */

    function handleError(error) {

        console.error(
            '🔴 Bubblegum WebSocket error:',
            error
        );


        emit(
            'error',
            error
        );
    }


    /* ========================================================
       CONNECTION CLOSED
       ======================================================== */

    function handleClose(event) {

        console.warn(
            'Bubblegum WebSocket disconnected.',
            event.code,
            event.reason
        );


        stopHeartbeat();


        emit(
            'disconnected',
            event
        );


        if (!intentionallyClosed) {

            scheduleReconnect();
        }
    }


    /* ========================================================
       RECONNECT
       ======================================================== */

    function scheduleReconnect() {

        if (intentionallyClosed) {
            return;
        }


        if (
            reconnectAttempts >=
            MAX_RECONNECT_ATTEMPTS
        ) {

            console.error(
                'Bubblegum WebSocket: maximum reconnect attempts reached.'
            );

            emit(
                'reconnect_failed'
            );

            return;
        }


        if (reconnectTimer) {
            return;
        }


        const delay =
            Math.min(
                INITIAL_RECONNECT_DELAY *
                Math.pow(
                    2,
                    reconnectAttempts
                ),

                MAX_RECONNECT_DELAY
            );


        reconnectAttempts++;


        console.log(
            `Bubblegum WebSocket: reconnecting in ${delay}ms...`
        );


        emit(
            'reconnecting',
            {
                attempt:
                    reconnectAttempts,

                delay:
                    delay
            }
        );


        reconnectTimer =
            setTimeout(
                () => {

                    reconnectTimer = null;

                    connect();

                },
                delay
            );
    }


    /* ========================================================
       SEND DATA
       ======================================================== */

    function send(payload) {

        if (
            !socket ||
            socket.readyState !==
            WebSocket.OPEN
        ) {

            console.warn(
                'Bubblegum WebSocket is not connected.'
            );

            return false;
        }


        try {

            socket.send(
                JSON.stringify(payload)
            );

            return true;

        } catch (error) {

            console.error(
                'Bubblegum WebSocket send failed:',
                error
            );

            return false;
        }
    }


    /* ========================================================
       RECEIVE MESSAGE
       ======================================================== */

    function handleMessage(event) {

        let payload;


        try {

            payload =
                JSON.parse(
                    event.data
                );

        } catch (error) {

            console.error(
                'Invalid WebSocket JSON:',
                event.data
            );

            return;
        }


        console.log(
            '📨 WebSocket event:',
            payload
        );


        if (!payload.type) {
            return;
        }


        switch (payload.type) {


            /* ================================================
               AUTHENTICATED
               ================================================ */

            case 'authenticated':

                emit(
                    'authenticated',
                    payload
                );


                /*
                 * Automatically join current conversation.
                 */

                if (
                    currentConversationId
                ) {

                    joinConversation(
                        currentConversationId
                    );
                }

                break;


            /* ================================================
               MESSAGE
               ================================================ */

            case 'message':

                emit(
                    'message',
                    payload
                );

                break;


            /* ================================================
               TYPING
               ================================================ */

            case 'typing':

                emit(
                    'typing',
                    payload
                );

                break;


            /* ================================================
               JOINED
               ================================================ */

            case 'joined':

                emit(
                    'joined',
                    payload
                );

                break;


            /* ================================================
               LEFT
               ================================================ */

            case 'left':

                emit(
                    'left',
                    payload
                );

                break;


            /* ================================================
               PONG
               ================================================ */

            case 'pong':

                emit(
                    'pong',
                    payload
                );

                break;


            /* ================================================
               ERROR
               ================================================ */

            case 'error':

                console.error(
                    'WebSocket server:',
                    payload.message
                );


                emit(
                    'server_error',
                    payload
                );

                break;


            /* ================================================
               UNKNOWN
               ================================================ */

            default:

                console.warn(
                    'Unknown WebSocket event:',
                    payload
                );

                emit(
                    'unknown',
                    payload
                );

        }
    }


    /* ========================================================
       JOIN CONVERSATION
       ======================================================== */

    function joinConversation(
        conversationId
    ) {

        conversationId =
            Number(conversationId);


        if (
            !conversationId ||
            conversationId <= 0
        ) {

            return false;
        }


        currentConversationId =
            conversationId;


        return send({
            type: 'join',

            conversation_id:
                conversationId
        });
    }


    /* ========================================================
       LEAVE CONVERSATION
       ======================================================== */

    function leaveConversation(
        conversationId
    ) {

        conversationId =
            Number(conversationId);


        if (
            !conversationId ||
            conversationId <= 0
        ) {

            return false;
        }


        return send({
            type: 'leave',

            conversation_id:
                conversationId
        });
    }


    /* ========================================================
       SEND REAL-TIME MESSAGE EVENT
       ======================================================== */

    function sendMessage(
        conversationId,
        message
    ) {

        conversationId =
            Number(conversationId);


        if (
            !conversationId ||
            !message
        ) {

            return false;
        }


        return send({

            type: 'message',

            conversation_id:
                conversationId,

            message:
                String(message)
        });
    }


    /* ========================================================
       TYPING START
       ======================================================== */

    function startTyping(
        conversationId
    ) {

        conversationId =
            Number(conversationId);


        if (!conversationId) {
            return;
        }


        send({

            type: 'typing',

            conversation_id:
                conversationId,

            is_typing:
                true
        });
    }


    /* ========================================================
       TYPING STOP
       ======================================================== */

    function stopTyping(
        conversationId
    ) {

        conversationId =
            Number(conversationId);


        if (!conversationId) {
            return;
        }


        send({

            type: 'typing',

            conversation_id:
                conversationId,

            is_typing:
                false
        });
    }


    /* ========================================================
       HEARTBEAT
       ======================================================== */

    function startHeartbeat() {

        stopHeartbeat();


        heartbeatTimer =
            setInterval(
                () => {

                    if (
                        socket &&
                        socket.readyState ===
                        WebSocket.OPEN
                    ) {

                        send({
                            type: 'ping'
                        });

                    }

                },
                15000
            );
    }


    function stopHeartbeat() {

        if (heartbeatTimer) {

            clearInterval(
                heartbeatTimer
            );

            heartbeatTimer = null;
        }
    }


    /* ========================================================
       DISCONNECT
       ======================================================== */

    function disconnect() {

        intentionallyClosed = true;


        stopHeartbeat();


        if (reconnectTimer) {

            clearTimeout(
                reconnectTimer
            );

            reconnectTimer = null;
        }


        if (socket) {

            socket.close();

            socket = null;
        }
    }


    /* ========================================================
       STATUS
       ======================================================== */

    function isConnected() {

        return (
            socket &&
            socket.readyState ===
            WebSocket.OPEN
        );
    }


    /* ========================================================
       PUBLIC API
       ======================================================== */

    window.BubblegumSocket = {

        connect,

        disconnect,

        send,

        on,

        off,

        emit,

        joinConversation,

        leaveConversation,

        sendMessage,

        startTyping,

        stopTyping,

        isConnected,

        getUserId: () =>
            currentUserId,

        getConversationId: () =>
            currentConversationId

    };


    /* ========================================================
       AUTO CONNECT
       ======================================================== */

    document.addEventListener(
        'DOMContentLoaded',
        () => {

            detectUser();


            if (currentUserId) {

                connect();

            }

        }
    );


    /* ========================================================
       PAGE CLEANUP
       ======================================================== */

    window.addEventListener(
        'beforeunload',
        () => {

            intentionallyClosed = true;

            stopHeartbeat();

        }
    );


})();