import os
import time
from contextlib import asynccontextmanager

import psycopg
from fastapi import FastAPI, HTTPException
from google import genai
from google.genai import types
from pydantic import BaseModel, Field

DATABASE_URL = os.environ["DATABASE_URL"]
MODEL = os.getenv("GEMINI_MODEL", "gemini-2.5-flash")
client = genai.Client(api_key=os.environ["GEMINI_API_KEY"])

SYSTEM_PROMPT = (
    "You are a helpful assistant on a WordPress website. "
    "Answer clearly and concisely."
)


def get_conn():
    return psycopg.connect(DATABASE_URL, autocommit=True)


@asynccontextmanager
async def lifespan(app: FastAPI):
    # Wait for Postgres to be ready, then create the table
    for _ in range(30):
        try:
            with get_conn() as conn:
                conn.execute("""
                    CREATE TABLE IF NOT EXISTS chat_messages (
                        id SERIAL PRIMARY KEY,
                        session_id TEXT NOT NULL,
                        role TEXT NOT NULL,
                        content TEXT NOT NULL,
                        created_at TIMESTAMPTZ DEFAULT NOW()
                    );
                    CREATE INDEX IF NOT EXISTS idx_chat_session
                        ON chat_messages (session_id, id);
                """)
            break
        except psycopg.OperationalError:
            time.sleep(2)
    yield


app = FastAPI(lifespan=lifespan)


class ChatRequest(BaseModel):
    session_id: str = Field(min_length=1, max_length=100)
    message: str = Field(min_length=1, max_length=4000)


@app.get("/health")
def health():
    return {"status": "ok"}


@app.post("/chat")
def chat(req: ChatRequest):
    with get_conn() as conn:
        # Last 20 messages as context
        rows = conn.execute(
            """SELECT role, content FROM (
                   SELECT id, role, content FROM chat_messages
                   WHERE session_id = %s ORDER BY id DESC LIMIT 20
               ) t ORDER BY id ASC""",
            (req.session_id,),
        ).fetchall()

        history = [
            types.Content(role=r, parts=[types.Part(text=c)]) for r, c in rows
        ]
        history.append(
            types.Content(role="user", parts=[types.Part(text=req.message)])
        )

        try:
            response = client.models.generate_content(
                model=MODEL,
                contents=history,
                config=types.GenerateContentConfig(system_instruction=SYSTEM_PROMPT),
            )
            reply = response.text or "Sorry, I couldn't generate a response."
        except Exception as e:
            raise HTTPException(status_code=502, detail=f"Gemini error: {e}")

        conn.execute(
            "INSERT INTO chat_messages (session_id, role, content) VALUES (%s,'user',%s),(%s,'model',%s)",
            (req.session_id, req.message, req.session_id, reply),
        )

    return {"reply": reply}