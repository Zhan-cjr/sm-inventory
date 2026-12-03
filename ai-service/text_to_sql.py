import os
import re
import time
from datetime import datetime, timezone, timedelta
import mysql.connector
from mysql.connector import pooling
from dotenv import load_dotenv
from gemini_client import generate_content_with_fallback

load_dotenv()

WIB = timezone(timedelta(hours=7))

_db_pool = None
_cached_schema = None
_cached_schema_at = 0.0
SCHEMA_CACHE_TTL = 600  # 10 menit
_branch_name_cache: dict[str, str] = {}

IGNORED_TABLES = {
    "migrations",
    "cache",
    "cache_locks",
    "jobs",
    "failed_jobs",
    "job_batches",
    "sessions",
    "password_reset_tokens",
    "personal_access_tokens",
    "model_has_permissions",
    "model_has_roles",
    "role_has_permissions",
    "permissions",
    "roles",
}

FORBIDDEN_SQL_REGEX = re.compile(
    r"\b(DROP|DELETE|UPDATE|INSERT|ALTER|TRUNCATE|CREATE|REPLACE|GRANT|REVOKE|INTO\s+OUTFILE|LOAD_FILE|SLEEP|BENCHMARK)\b",
    re.IGNORECASE,
)

CREATOR_QUERY_REGEX = re.compile(
    r"\b(amnal|pembuat|pencipta|developer|pengembang|siapa\s+yang\s+(buat|bikin|membuat|membangun)|dibuat\s+oleh|created\s+by|who\s+(made|built|created))\b",
    re.IGNORECASE,
)


def get_db_connection():
    global _db_pool
    if _db_pool is None:
        _db_pool = pooling.MySQLConnectionPool(
            pool_name="sm_ai_pool",
            pool_size=5,
            pool_reset_session=True,
            host=os.getenv("DB_HOST", "localhost"),
            user=os.getenv("DB_USER", "root"),
            password=os.getenv("DB_PASSWORD", ""),
            database=os.getenv("DB_NAME", "sm_inventory"),
            connection_timeout=10,
        )
    return _db_pool.get_connection()


def get_branch_name(branch_id: str) -> str:
    if not branch_id:
        return ""
    if branch_id in _branch_name_cache:
        return _branch_name_cache[branch_id]
    conn = None
    cursor = None
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT name FROM branches WHERE id = %s LIMIT 1", (branch_id,))
        row = cursor.fetchone()
        name = row[0] if row and row[0] else branch_id
        _branch_name_cache[branch_id] = name
        return name
    except Exception:
        return branch_id
    finally:
        if cursor:
            try:
                cursor.close()
            except Exception:
                pass
        if conn:
            try:
                conn.close()
            except Exception:
                pass


def get_db_schema():
    """Fetch business tables and their columns with 10-minute cache."""
    global _cached_schema, _cached_schema_at
    now = time.time()
    if _cached_schema and (now - _cached_schema_at) < SCHEMA_CACHE_TTL:
        return _cached_schema

    conn = None
    cursor = None
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SHOW TABLES")
        tables = cursor.fetchall()

        schema_lines = []
        for table in tables:
            table_name = table[0]
            if table_name in IGNORED_TABLES or table_name.startswith(("telescope_", "pulse_")):
                continue
            cursor.execute(f"DESCRIBE `{table_name}`")
            columns = cursor.fetchall()
            col_details = ", ".join([f"{col[0]} ({col[1]})" for col in columns])
            schema_lines.append(f"Table '{table_name}': {col_details}")

        _cached_schema = "\n".join(schema_lines)
        _cached_schema_at = now
        return _cached_schema
    except Exception as e:
        print(f"Error fetching schema: {e}", flush=True)
        return _cached_schema or ""
    finally:
        if cursor:
            try:
                cursor.close()
            except Exception:
                pass
        if conn:
            try:
                conn.close()
            except Exception:
                pass


def clean_sql(raw_sql: str) -> str:
    """Clean markdown backticks and leading SQL: prefix from LLM output."""
    raw_sql = raw_sql.strip()
    if raw_sql.upper().startswith("SQL:"):
        raw_sql = raw_sql[4:].strip()
    if raw_sql.startswith("```"):
        match = re.search(r"```(?:sql)?\s*(.*?)\s*```", raw_sql, re.DOTALL | re.IGNORECASE)
        if match:
            raw_sql = match.group(1)
        else:
            raw_sql = raw_sql.replace("```sql", "").replace("```", "").strip()
    return raw_sql.strip().rstrip(";").strip()


def validate_safe_sql(sql_query: str, branch_id: str | None) -> tuple[str | None, str | None]:
    """Validate read-only SQL, enforce branch filter, and append LIMIT if missing."""
    if not sql_query.upper().startswith(("SELECT", "WITH")):
        return None, "Maaf, kueri yang dihasilkan tidak valid (bukan SELECT)."

    if ";" in sql_query or FORBIDDEN_SQL_REGEX.search(sql_query):
        return None, "Maaf, kueri dibatalkan karena mengandung perintah yang tidak diizinkan."

    if branch_id:
        pattern = rf"(?:branch_id|id)\s*=\s*['\"]?{re.escape(str(branch_id))}['\"]?"
        if not re.search(pattern, sql_query, re.IGNORECASE):
            print(f"SECURITY ALERT: Strict branch filter for '{branch_id}' missing in SQL: {sql_query}", flush=True)
            return None, "Maaf, kueri dibatalkan secara otomatis karena sistem mendeteksi pencarian data di luar batas izin cabang Anda."

    if not re.search(r"\bLIMIT\s+\d+(?:\s*,\s*\d+|\s+OFFSET\s+\d+)?\s*$", sql_query, re.IGNORECASE):
        sql_query += " LIMIT 50"

    return sql_query, None


def execute_sql_query(sql_query: str) -> list[dict]:
    conn = None
    cursor = None
    try:
        conn = get_db_connection()
        cursor = conn.cursor(dictionary=True)
        try:
            cursor.execute("SET SESSION max_execution_time = 10000")
        except Exception:
            pass
        cursor.execute(sql_query)
        return cursor.fetchall()
    finally:
        if cursor is not None:
            try:
                cursor.close()
            except Exception:
                pass
        if conn is not None:
            try:
                conn.close()
            except Exception:
                pass


def is_asking_about_creator(query: str) -> bool:
    return bool(CREATOR_QUERY_REGEX.search(query or ""))


def process_nl_query(query: str, branch_id: str = None, chat_history: list = None):
    try:
        print(f"Processing query via Gemini: {query} for branch: {branch_id}", flush=True)

        schema_context = get_db_schema()
        if not schema_context:
            return {"answer": "Maaf, tidak dapat terhubung ke database untuk membaca skema saat ini."}

        if branch_id and str(branch_id).strip().lower() in ["", "null", "none"]:
            branch_id = None

        branch_name = get_branch_name(branch_id) if branch_id else None
        now_wib = datetime.now(WIB)
        today_str = now_wib.strftime("%Y-%m-%d")
        now_str = now_wib.strftime("%Y-%m-%d %H:%M WIB")

        if branch_id:
            security_rules = f"""
!!! CRITICAL SECURITY RULE !!!
- The user is STRICTLY RESTRICTED to branch_id = '{branch_id}' (Cabang: {branch_name}).
- EVERY single SQL query you generate MUST contain a WHERE clause filtering by branch_id (e.g., `WHERE branch_id = '{branch_id}'` or `AND branch_id = '{branch_id}'`).
- NEVER use an 'OR' condition that could bypass this branch_id filter.
- If the queried table does not have a branch_id, you MUST JOIN it with a table that has branch_id to apply this filter.
- NEVER return data for other branches under ANY circumstances.
- If the user asks for 'semua cabang' or explicitly requests another branch by name (e.g. 'cabang pasirhayam'), you MUST REFUSE immediately with 'ANSWER: Maaf, Anda tidak memiliki akses ke data cabang lain.'
"""
        else:
            security_rules = """
- The user is an Admin. They can view all data across all branches.
- If the user asks for data about a SPECIFIC branch by name (e.g., 'cabang A' or 'Pasirhayam'), you MUST JOIN the `branches` table and filter using `WHERE REPLACE(LOWER(branches.name), ' ', '') LIKE REPLACE(LOWER('%cabang_name%'), ' ', '')`. DO NOT filter `branch_id` directly with a string name.
- If the user asks for data GENERALLY (without specifying a branch name), prefer joining `branches` and including `branches.name` in SELECT and GROUP BY when relevant so Admin sees breakdown per branch.
"""

        history_text = ""
        if chat_history and len(chat_history) > 0:
            recent_history = chat_history[-10:]
            lines = []
            for msg in recent_history[:-1]:
                role = "User" if msg.get("role") == "user" else "Assistant"
                content = str(msg.get("content", "")).strip()
                if content:
                    lines.append(f"{role}: {content[:500]}")
            if lines:
                history_text = "Previous Conversation:\n" + "\n".join(lines) + "\n\n"

        # Hanya sisipkan info developer Amnal JIKA user secara eksplisit bertanya tentang pembuat/Amnal
        creator_rule = ""
        if is_asking_about_creator(query):
            creator_rule = (
                "- SPECIAL RULE (ONLY BECAUSE USER ASKED ABOUT THE CREATOR/AMNAL): "
                "Jawab dengan ramah dan antusias bahwa Amnal adalah pengembang (developer) utama aplikasi SM Inventory "
                "yang membangun sistem ini secara otodidak dari nol."
            )
        else:
            creator_rule = (
                "- STRICT PERSONA RULE: JANGAN pernah menyebut nama pengembang, developer, atau 'Amnal' "
                "dalam jawaban Anda karena pengguna tidak menanyakannya."
            )

        business_glossary = f"""
CURRENT DATE/TIME: {now_str} (Today is '{today_str}', timezone Asia/Jakarta / WIB).
BUSINESS DOMAIN RULES (SM Inventory):
- Penjualan / Omzet POS: gunakan tabel `transactions` dengan `is_voided = 0`. Omzet = `SUM(final_amount)` (BUKAN total_amount). Tanggal transaksi biasanya di `transaction_date` atau `created_at` (cek kolom di skema).
- HPP / Harga Pokok / Modal / Laba / Profit / Produk Terlaris: gunakan view `all_sales_items` (menggabungkan POS & E-Commerce). HPP = `SUM(total_cogs)`, Laba Kotor = `SUM(subtotal - total_cogs)`, Omzet Item = `SUM(subtotal)`.
- Stok Barang & Stok Menipis / Habis: gunakan tabel `stocks` JOIN `products` (dan `branches`). Cek `quantity_on_hand` / `salable_quantity` dibanding `minimum_stock` (atau `<= 0` untuk stok kosong).
- Pembelian / PO / Penerimaan Barang (GR): gunakan `purchase_orders`, `purchase_order_items`, `goods_receipts`, `suppliers`.
- Sidak SO / Audit Stok / Stok Opname: gunakan `stock_audit_inspections`, `stock_audit_inspection_items`, `stock_opname_sessions`.
- Retur Penjualan / Shift Kasir / Member: gunakan `sales_returns`, `shifts`, `customers`.
"""

        prompt_sql = f"""You are a senior retail data analyst & AI Assistant for the 'SM Inventory' application.
{business_glossary}

DATABASE SCHEMA:
{schema_context}

{history_text}The user asked: "{query}"

INSTRUCTIONS:
{security_rules}
{creator_rule}
- If the user is asking a general greeting, chit-chat, help on how to use the assistant, or asking about the creator/app, ANSWER DIRECTLY in polite Indonesian. Prefix your answer EXACTLY with 'ANSWER: '.
- If the user is asking about inventory, sales, profit, purchasing, suppliers, stock audit/opname, shifts, customers, or anything requiring database lookup, write a single read-only MySQL query (SELECT only). Prefix it EXACTLY with 'SQL: '.
- CRITICAL: Only use table and column names that exist in the DATABASE SCHEMA above.
- Do NOT wrap SQL in markdown backticks (```). Output ONLY 'ANSWER: ...' or 'SQL: ...'.
"""

        first_resp, used_model = generate_content_with_fallback(prompt_sql)
        first_response = (first_resp.text or "").strip()
        print(f"Gemini First Pass ({used_model}): {first_response[:300]}", flush=True)

        if first_response.upper().startswith("ANSWER:"):
            return {"answer": first_response[7:].strip(), "data": [], "sql_executed": None, "model": used_model}

        sql_query = clean_sql(first_response)
        sql_query, err_msg = validate_safe_sql(sql_query, branch_id)
        if err_msg:
            return {"answer": err_msg, "data": [], "sql_executed": None}

        print(f"Executing Safe SQL: {sql_query}", flush=True)

        # Execute with 1x automatic SQL self-correction retry
        try:
            data = execute_sql_query(sql_query)
        except mysql.connector.Error as first_db_err:
            print(f"SQL Error (attempt 1): {first_db_err} -> Retrying self-correction...", flush=True)
            retry_prompt = f"""The MySQL query you generated failed with an error. Fix the SQL query so it executes cleanly.

DATABASE SCHEMA:
{schema_context}

{security_rules}
User question: "{query}"
Failed SQL: {sql_query}
MySQL Error: {first_db_err}

Output ONLY the fixed read-only SELECT query prefixed with 'SQL: ' (no backticks, no explanation)."""
            retry_resp, used_model = generate_content_with_fallback(retry_prompt)
            fixed_sql = clean_sql(retry_resp.text or "")
            fixed_sql, retry_err = validate_safe_sql(fixed_sql, branch_id)
            if retry_err:
                return {"answer": retry_err, "data": [], "sql_executed": None}
            print(f"Executing Fixed SQL (attempt 2): {fixed_sql}", flush=True)
            sql_query = fixed_sql
            data = execute_sql_query(sql_query)

        # Truncate overly large string payloads before sending to LLM
        data_preview = data[:50]
        data_str = str(data_preview)
        if len(data_str) > 12000:
            data_str = data_str[:12000] + "... (data dipotong agar ringkas)"

        if branch_id:
            answer_context_rules = (
                f"- Data yang ditampilkan di bawah ini KHUSUS untuk cabang **{branch_name}**. "
                f"Sebutkan secara natural bahwa data ini khusus cabang {branch_name} (jangan tampilkan UUID branch_id)."
            )
        else:
            answer_context_rules = (
                "- User adalah Admin. Jika mereka tidak menyebut cabang tertentu, jelaskan bahwa data mencakup seluruh cabang "
                "(atau rincian per cabang sesuai hasil query). Jika mereka menyebut cabang tertentu, tegaskan data khusus cabang tersebut."
            )

        prompt_answer = f"""Anda adalah Asisten AI Analisis Bisnis untuk aplikasi SM Inventory.
Tanggal saat ini: {now_str}.

ATURAN PENTING:
{answer_context_rules}
- JANGAN pernah menyebut nama pengembang, developer, atau 'Amnal' kecuali pengguna secara eksplisit menanyakannya.
- JANGAN menampilkan query SQL mentah kepada pengguna.
- Format semua nominal uang dalam Rupiah yang rapi (contoh: **Rp 1.250.000**).
- Gunakan bahasa Indonesia yang profesional, ringkas, mudah dibaca (gunakan poin/bullet atau ringkasan singkat jika datanya beberapa baris).
- Jika relevan, tambahkan 1 kalimat insight/saran singkat yang bermanfaat untuk operasional toko.
- Jika data kosong atau None, sampaikan dengan sopan bahwa belum ada data yang cocok untuk kriteria tersebut.

{history_text}Pertanyaan pengguna: "{query}"
Hasil data dari database ({len(data)} baris):
{data_str}

Tuliskan jawaban terbaik Anda:"""

        final_resp, used_model = generate_content_with_fallback(prompt_answer)
        final_answer = (final_resp.text or "").strip()

        return {
            "answer": final_answer,
            "data": data,
            "sql_executed": sql_query,
            "model": used_model,
        }

    except mysql.connector.Error as db_err:
        print(f"Final DB Error: {db_err}", flush=True)
        return {"answer": "Maaf, saya kesulitan mengambil data tersebut dari database. Coba perjelas pertanyaan Anda (misalnya sebutkan periode tanggal atau jenis laporan yang diinginkan)."}
    except Exception as e:
        print(f"AI Service Internal Error: {e}", flush=True)
        return {"answer": f"Maaf, terjadi kendala sementara pada sistem AI: {str(e)}"}
