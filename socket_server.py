import asyncio
import json
import logging
import os
from datetime import datetime

import websockets
from websockets.server import serve


# ============================================================
# CONFIGURATION
# ============================================================

HOST = "0.0.0.0"
PORT = 8765

# Maximum message size: 64 KB
MAX_MESSAGE_SIZE = 64 * 1024


# ============================================================
# LOGGING
# ============================================================

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s | %(levelname)s | %(message)s"
)

logger = logging.getLogger("bubblegum")


# ============================================================
# CONNECTED USERS
# ============================================================

# user_id -> set(websocket connections)
connected_users = {}


# websocket -> user_id
connection_users = {}


# websocket -> metadata
connections = {}


# ============================================================
# UTILITY FUNCTIONS
# ============================================================

def now():
    """
    Return current server time.
    """
    return datetime.now().strftime("%Y-%m-%d %H:%M:%S")


async def send_json(websocket, payload):
    """
    Safely send JSON to a WebSocket client.
    """

    try:
        await websocket.send(
            json.dumps(
                payload,
                ensure_ascii=False
            )
        )

    except Exception as error:
        logger.warning(
            "Failed to send message: %s",
            error
        )


async def send_error(websocket, message):
    """
    Send standardized error response.
    """

    await send_json(
        websocket,
        {
            "type": "error",
            "message": message
        }
    )


# ============================================================
# USER CONNECTION MANAGEMENT
# ============================================================

async def register_connection(websocket, user_id):
    """
    Register a WebSocket connection for a user.
    """

    user_id = int(user_id)

    if user_id not in connected_users:
        connected_users[user_id] = set()

    connected_users[user_id].add(websocket)

    connection_users[websocket] = user_id

    connections[websocket] = {
        "user_id": user_id,
        "connected_at": now()
    }

    logger.info(
        "User %s connected",
        user_id
    )


async def unregister_connection(websocket):
    """
    Remove WebSocket connection.
    """

    user_id = connection_users.pop(
        websocket,
        None
    )

    connections.pop(
        websocket,
        None
    )

    if user_id is None:
        return

    user_connections = connected_users.get(
        user_id
    )

    if user_connections:
        user_connections.discard(
            websocket
        )

        if not user_connections:
            connected_users.pop(
                user_id,
                None
            )

    logger.info(
        "User %s disconnected",
        user_id
    )


# ============================================================
# ONLINE CHECK
# ============================================================

def is_user_online(user_id):
    """
    Check whether a user currently has
    at least one active WebSocket connection.
    """

    return (
        int(user_id) in connected_users
        and
        len(connected_users[int(user_id)]) > 0
    )


# ============================================================
# SEND TO USER
# ============================================================

async def send_to_user(user_id, payload):
    """
    Send an event to every active connection
    belonging to a user.
    """

    user_id = int(user_id)

    sockets = connected_users.get(
        user_id,
        set()
    )

    if not sockets:
        return

    await asyncio.gather(
        *[
            send_json(socket, payload)
            for socket in sockets.copy()
        ],
        return_exceptions=True
    )


# ============================================================
# BROADCAST TO CONVERSATION
# ============================================================

async def broadcast_conversation(
    conversation_id,
    payload,
    exclude_websocket=None
):
    """
    Broadcast an event to connected users.

    NOTE:
    Membership verification should eventually be
    performed through your PHP/backend before allowing
    sensitive conversation events.
    """

    conversation_id = int(
        conversation_id
    )

    recipients = set()

    for websocket, metadata in connections.items():

        if websocket == exclude_websocket:
            continue

        subscribed_conversation = metadata.get(
            "conversation_id"
        )

        if subscribed_conversation == conversation_id:
            recipients.add(websocket)

    if not recipients:
        return

    await asyncio.gather(
        *[
            send_json(socket, payload)
            for socket in recipients
        ],
        return_exceptions=True
    )


# ============================================================
# MESSAGE EVENT
# ============================================================

async def handle_message(
    websocket,
    payload
):
    """
    Handle real-time message event.

    IMPORTANT:
    The actual database INSERT should remain
    in send_message.php.

    PHP should create the authoritative message,
    then WebSocket distributes the event.
    """

    user_id = connection_users.get(
        websocket
    )

    if user_id is None:
        await send_error(
            websocket,
            "Authentication required."
        )
        return

    conversation_id = payload.get(
        "conversation_id"
    )

    message = payload.get(
        "message"
    )

    if not conversation_id:
        await send_error(
            websocket,
            "Conversation ID is required."
        )
        return

    if not isinstance(message, str):
        await send_error(
            websocket,
            "Message must be text."
        )
        return

    message = message.strip()

    if not message:
        await send_error(
            websocket,
            "Message cannot be empty."
        )
        return

    if len(message) > 5000:
        await send_error(
            websocket,
            "Message is too long."
        )
        return

    # --------------------------------------------------------
    # Temporary event
    #
    # The authoritative message should come from PHP:
    #
    # send_message.php
    #
    # This server distributes the event.
    # --------------------------------------------------------

    event = {
        "type": "message",
        "conversation_id": int(
            conversation_id
        ),
        "message": {
            "sender_id": int(user_id),
            "message": message,
            "message_type": "text",
            "created_at": now()
        }
    }

    await broadcast_conversation(
        conversation_id,
        event,
        exclude_websocket=None
    )


# ============================================================
# TYPING EVENT
# ============================================================

async def handle_typing(
    websocket,
    payload
):
    """
    Notify other users that the current user
    is typing.
    """

    user_id = connection_users.get(
        websocket
    )

    if user_id is None:
        return

    conversation_id = payload.get(
        "conversation_id"
    )

    is_typing = bool(
        payload.get(
            "is_typing",
            False
        )
    )

    if not conversation_id:
        return

    event = {
        "type": "typing",
        "conversation_id": int(
            conversation_id
        ),
        "user_id": int(user_id),
        "is_typing": is_typing
    }

    await broadcast_conversation(
        conversation_id,
        event,
        exclude_websocket=websocket
    )


# ============================================================
# JOIN CONVERSATION
# ============================================================

async def handle_join(
    websocket,
    payload
):
    """
    Subscribe a WebSocket connection to a conversation.

    Authorization should ultimately be checked against
    conversation_members.
    """

    user_id = connection_users.get(
        websocket
    )

    if user_id is None:
        await send_error(
            websocket,
            "Authentication required."
        )
        return

    conversation_id = payload.get(
        "conversation_id"
    )

    if not conversation_id:
        await send_error(
            websocket,
            "Conversation ID is required."
        )
        return

    conversation_id = int(
        conversation_id
    )

    connections[websocket][
        "conversation_id"
    ] = conversation_id

    await send_json(
        websocket,
        {
            "type": "joined",
            "conversation_id": conversation_id
        }
    )

    logger.info(
        "User %s joined conversation %s",
        user_id,
        conversation_id
    )


# ============================================================
# LEAVE CONVERSATION
# ============================================================

async def handle_leave(
    websocket,
    payload
):
    """
    Remove the connection from a conversation.
    """

    conversation_id = payload.get(
        "conversation_id"
    )

    current = connections.get(
        websocket
    )

    if not current:
        return

    if (
        current.get("conversation_id")
        == int(conversation_id)
    ):
        current[
            "conversation_id"
        ] = None

    await send_json(
        websocket,
        {
            "type": "left",
            "conversation_id": int(
                conversation_id
            )
        }
    )


# ============================================================
# PING / HEARTBEAT
# ============================================================

async def handle_ping(
    websocket
):
    """
    Application-level heartbeat.
    """

    await send_json(
        websocket,
        {
            "type": "pong",
            "timestamp": now()
        }
    )


# ============================================================
# EVENT ROUTER
# ============================================================

async def handle_event(
    websocket,
    payload
):
    """
    Route incoming WebSocket events.
    """

    if not isinstance(payload, dict):
        await send_error(
            websocket,
            "Invalid JSON payload."
        )
        return

    event_type = payload.get(
        "type"
    )

    if event_type == "join":
        await handle_join(
            websocket,
            payload
        )

    elif event_type == "leave":
        await handle_leave(
            websocket,
            payload
        )

    elif event_type == "message":
        await handle_message(
            websocket,
            payload
        )

    elif event_type == "typing":
        await handle_typing(
            websocket,
            payload
        )

    elif event_type == "ping":
        await handle_ping(
            websocket
        )

    else:
        await send_error(
            websocket,
            f"Unknown event type: {event_type}"
        )


# ============================================================
# CLIENT CONNECTION
# ============================================================

async def client_handler(websocket):
    """
    Main WebSocket connection handler.
    """

    logger.info(
        "New WebSocket connection: %s",
        websocket.remote_address
    )

    try:

        # ----------------------------------------------------
        # FIRST MESSAGE = AUTHENTICATION
        # ----------------------------------------------------

        raw = await asyncio.wait_for(
            websocket.recv(),
            timeout=15
        )

        try:
            payload = json.loads(raw)

        except json.JSONDecodeError:

            await send_error(
                websocket,
                "Invalid JSON."
            )

            return

        if payload.get("type") != "auth":

            await send_error(
                websocket,
                "First event must be auth."
            )

            return

        user_id = payload.get(
            "user_id"
        )

        if not user_id:

            await send_error(
                websocket,
                "User ID is required."
            )

            return

        try:
            user_id = int(user_id)

        except (ValueError, TypeError):

            await send_error(
                websocket,
                "Invalid user ID."
            )

            return

        if user_id <= 0:

            await send_error(
                websocket,
                "Invalid user ID."
            )

            return


        # ----------------------------------------------------
        # REGISTER
        # ----------------------------------------------------

        await register_connection(
            websocket,
            user_id
        )


        # ----------------------------------------------------
        # AUTH SUCCESS
        # ----------------------------------------------------

        await send_json(
            websocket,
            {
                "type": "authenticated",
                "user_id": user_id,
                "online": True,
                "timestamp": now()
            }
        )


        # ----------------------------------------------------
        # MAIN LOOP
        # ----------------------------------------------------

        async for raw_message in websocket:

            if len(raw_message) > MAX_MESSAGE_SIZE:

                await send_error(
                    websocket,
                    "Message payload too large."
                )

                continue

            try:

                payload = json.loads(
                    raw_message
                )

            except json.JSONDecodeError:

                await send_error(
                    websocket,
                    "Invalid JSON payload."
                )

                continue

            await handle_event(
                websocket,
                payload
            )


    except asyncio.TimeoutError:

        logger.warning(
            "WebSocket authentication timeout."
        )


    except websockets.exceptions.ConnectionClosed:

        logger.info(
            "WebSocket connection closed."
        )


    except Exception as error:

        logger.exception(
            "WebSocket error: %s",
            error
        )


    finally:

        await unregister_connection(
            websocket
        )


# ============================================================
# SERVER
# ============================================================

async def main():

    logger.info(
        "Starting Bubblegum WebSocket server..."
    )

    logger.info(
        "Listening on ws://%s:%s",
        HOST,
        PORT
    )

    async with serve(
        client_handler,
        HOST,
        PORT,
        max_size=MAX_MESSAGE_SIZE,
        ping_interval=20,
        ping_timeout=20
    ):

        logger.info(
            "Bubblegum WebSocket server is READY."
        )

        await asyncio.Future()


# ============================================================
# ENTRY POINT
# ============================================================

if __name__ == "__main__":

    try:

        asyncio.run(
            main()
        )

    except KeyboardInterrupt:

        logger.info(
            "Bubblegum WebSocket server stopped."
        )