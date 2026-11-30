import json
import logging
import math
import os
import sqlite3
from contextlib import contextmanager
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse


DATABASE_PATH = os.environ.get("DATABASE_PATH", "/data/pos_db.sqlite3")
CATEGORIES = {"Burgers", "Silog", "Sides", "Drinks"}
DEFAULT_PRODUCTS = [
    {"id": "hamburger", "name": "Hamburger", "category": "Burgers", "price": 99, "emoji": "🍔"},
    {"id": "cheeseburger", "name": "Cheeseburger", "category": "Burgers", "price": 119, "emoji": "🍔"},
    {"id": "fries", "name": "Fries", "category": "Sides", "price": 59, "emoji": "🍟"},
    {"id": "tocilog", "name": "Tocilog", "category": "Silog", "price": 109, "emoji": "🍳"},
    {"id": "porksilog", "name": "Porksilog", "category": "Silog", "price": 119, "emoji": "🍖"},
    {"id": "hotsilog", "name": "Hotsilog", "category": "Silog", "price": 99, "emoji": "🌭"},
    {"id": "chicksilog", "name": "Chicksilog", "category": "Silog", "price": 129, "emoji": "🍗"},
    {"id": "tapsilog", "name": "Tapsilog", "category": "Silog", "price": 129, "emoji": "🥩"},
    {"id": "softdrinks", "name": "Softdrinks", "category": "Drinks", "price": 35, "emoji": "🥤"},
    {"id": "ice-tea", "name": "Ice tea", "category": "Drinks", "price": 35, "emoji": "🧋"},
    {"id": "bottled-water", "name": "Bottled water", "category": "Drinks", "price": 25, "emoji": "💧"},
]


def connect_database():
    return sqlite3.connect(DATABASE_PATH, timeout=10)


@contextmanager
def database_session():
    database = connect_database()
    try:
        with database:
            yield database
    finally:
        database.close()


def initialize_database():
    directory = os.path.dirname(DATABASE_PATH)
    if directory:
        os.makedirs(directory, exist_ok=True)

    with database_session() as database:
        database.execute("PRAGMA journal_mode=WAL")
        database.execute(
            """CREATE TABLE IF NOT EXISTS products (
                id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                category TEXT NOT NULL,
                price REAL NOT NULL,
                emoji TEXT NOT NULL
            )"""
        )
        database.execute(
            """CREATE TABLE IF NOT EXISTS sales (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                idempotency_key TEXT NOT NULL UNIQUE,
                created_at TEXT NOT NULL,
                total REAL NOT NULL,
                received REAL NOT NULL,
                lines_json TEXT NOT NULL
            )"""
        )
        count = database.execute("SELECT COUNT(*) FROM products").fetchone()[0]
        if count == 0:
            database.executemany(
                "INSERT INTO products (id, name, category, price, emoji) VALUES (?, ?, ?, ?, ?)",
                [
                    (p["id"], p["name"], p["category"], p["price"], p["emoji"])
                    for p in DEFAULT_PRODUCTS
                ],
            )


class RequestError(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status = status


class PosHandler(BaseHTTPRequestHandler):
    def send_json(self, status, payload):
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def read_json(self):
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError as error:
            raise RequestError(400, "Invalid content length.") from error
        if length < 1 or length > 1_000_000:
            raise RequestError(400, "Request body is missing or too large.")
        try:
            return json.loads(self.rfile.read(length))
        except (UnicodeDecodeError, json.JSONDecodeError) as error:
            raise RequestError(400, "Request body must be valid JSON.") from error

    def do_GET(self):
        path = urlparse(self.path).path
        if path == "/api/health":
            try:
                with database_session() as database:
                    database.execute("SELECT 1")
            except sqlite3.Error:
                logging.exception("Health check database query failed")
                return self.send_json(500, {"error": "Database is unavailable."})
            return self.send_json(200, {"status": "ok"})
        if path == "/api/products":
            try:
                with database_session() as database:
                    rows = database.execute(
                        "SELECT id, name, category, price, emoji FROM products ORDER BY rowid"
                    ).fetchall()
            except sqlite3.Error:
                logging.exception("Could not load products")
                return self.send_json(500, {"error": "The shared menu could not be loaded."})
            return self.send_json(
                200,
                [
                    {"id": row[0], "name": row[1], "category": row[2], "price": float(row[3]), "emoji": row[4]}
                    for row in rows
                ],
            )
        if path == "/api/sales":
            try:
                with database_session() as database:
                    rows = database.execute(
                        """SELECT id, created_at, total, received, lines_json
                           FROM sales ORDER BY id DESC LIMIT 100"""
                    ).fetchall()
            except sqlite3.Error:
                logging.exception("Could not load sales")
                return self.send_json(500, {"error": "Sales history could not be loaded."})
            return self.send_json(200, [self.sale_response(row) for row in rows])
        if path in ("/", "/index.html"):
            return self.send_file("index.html", "text/html; charset=utf-8")
        if path == "/styles.css":
            return self.send_file("styles.css", "text/css; charset=utf-8")
        self.send_json(404, {"error": "Not found."})

    def do_PUT(self):
        if urlparse(self.path).path != "/api/products":
            return self.send_json(404, {"error": "Not found."})
        try:
            products = self.validate_products(self.read_json())
            with database_session() as database:
                database.execute("DELETE FROM products")
                database.executemany(
                    "INSERT INTO products (id, name, category, price, emoji) VALUES (?, ?, ?, ?, ?)",
                    [
                        (p["id"], p["name"], p["category"], p["price"], p["emoji"])
                        for p in products
                    ],
                )
            self.send_json(200, products)
        except RequestError as error:
            self.send_json(error.status, {"error": str(error)})
        except sqlite3.Error:
            logging.exception("Could not save products")
            self.send_json(500, {"error": "The shared menu could not be saved."})

    def do_POST(self):
        if urlparse(self.path).path != "/api/sales":
            return self.send_json(404, {"error": "Not found."})
        try:
            sale = self.create_sale(self.read_json())
            self.send_json(201, sale)
        except RequestError as error:
            self.send_json(error.status, {"error": str(error)})
        except sqlite3.Error:
            logging.exception("Could not record sale")
            self.send_json(500, {"error": "The sale could not be saved."})

    def send_file(self, filename, content_type):
        try:
            with open(filename, "rb") as file:
                body = file.read()
        except OSError:
            logging.exception("Could not read static file %s", filename)
            return self.send_json(500, {"error": "The web app could not be loaded."})
        self.send_response(200)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    @staticmethod
    def validate_products(value):
        if not isinstance(value, list) or len(value) > 500:
            raise RequestError(400, "Menu must be a list of up to 500 products.")
        products = []
        seen_ids = set()
        for product in value:
            if not isinstance(product, dict):
                raise RequestError(400, "Each product must be an object.")
            product_id = product.get("id")
            name = product.get("name")
            category = product.get("category")
            emoji = product.get("emoji", "🍽️")
            price = product.get("price")
            if (
                not isinstance(product_id, str)
                or not product_id
                or len(product_id) > 100
                or product_id in seen_ids
                or not isinstance(name, str)
                or not name.strip()
                or len(name) > 40
                or not isinstance(category, str)
                or category not in CATEGORIES
                or not isinstance(emoji, str)
                or len(emoji) > 16
                or isinstance(price, bool)
                or not isinstance(price, (int, float))
                or price <= 0
                or price > 1_000_000
                or not math.isfinite(price)
            ):
                raise RequestError(400, "One or more menu items have invalid fields.")
            seen_ids.add(product_id)
            products.append(
                {
                    "id": product_id,
                    "name": name.strip(),
                    "category": category,
                    "price": round(float(price), 2),
                    "emoji": emoji or "🍽️",
                }
            )
        return products

    @staticmethod
    def create_sale(value):
        if not isinstance(value, dict):
            raise RequestError(400, "Sale must be an object.")
        key = value.get("idempotency_key")
        items = value.get("items")
        received = value.get("received")
        if not isinstance(key, str) or not key or len(key) > 100:
            raise RequestError(400, "A valid sale request key is required.")
        if not isinstance(items, list) or not items or len(items) > 100:
            raise RequestError(400, "Sale must contain between 1 and 100 items.")
        if (
            isinstance(received, bool)
            or not isinstance(received, (int, float))
            or received <= 0
            or received > 1_000_000_000
            or not math.isfinite(received)
        ):
            raise RequestError(400, "Amount received must be a valid positive amount.")

        with database_session() as database:
            previous = database.execute(
                "SELECT id, created_at, total, received, lines_json FROM sales WHERE idempotency_key = ?",
                (key,),
            ).fetchone()
            if previous:
                return PosHandler.sale_response(previous)

            lines = []
            total = 0.0
            for item in items:
                if not isinstance(item, dict):
                    raise RequestError(400, "Sale items must be objects.")
                product_id = item.get("product_id")
                quantity = item.get("quantity")
                if (
                    not isinstance(product_id, str)
                    or isinstance(quantity, bool)
                    or not isinstance(quantity, int)
                    or quantity < 1
                    or quantity > 999
                ):
                    raise RequestError(400, "A sale item has invalid fields.")
                product = database.execute(
                    "SELECT name, price FROM products WHERE id = ?", (product_id,)
                ).fetchone()
                if product is None:
                    raise RequestError(400, "A product in this order is no longer on the menu.")
                price = float(product[1])
                lines.append(
                    {
                        "name": product[0],
                        "quantity": quantity,
                        "price": price,
                    }
                )
                total += price * quantity

            total = round(total, 2)
            received = round(float(received), 2)
            if received < total:
                raise RequestError(400, "Amount received is less than the sale total.")
            created_at = datetime.now(timezone.utc).isoformat()
            cursor = database.execute(
                """INSERT INTO sales (idempotency_key, created_at, total, received, lines_json)
                   VALUES (?, ?, ?, ?, ?)""",
                (key, created_at, total, received, json.dumps(lines, ensure_ascii=False)),
            )
            row = (cursor.lastrowid, created_at, total, received, json.dumps(lines, ensure_ascii=False))
            return PosHandler.sale_response(row)

    @staticmethod
    def sale_response(row):
        sale_id, created_at, total, received, lines_json = row
        return {
            "receipt_number": "WPK-" + str(sale_id).zfill(6),
            "created_at": created_at,
            "total": float(total),
            "received": float(received),
            "change": round(float(received) - float(total), 2),
            "lines": json.loads(lines_json),
        }

    def log_message(self, format_string, *args):
        logging.info("%s - %s", self.address_string(), format_string % args)


def main():
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    initialize_database()
    port = int(os.environ.get("PORT", "8000"))
    server = ThreadingHTTPServer(("0.0.0.0", port), PosHandler)
    logging.info("POS server listening on port %s", port)
    server.serve_forever()


if __name__ == "__main__":
    main()
