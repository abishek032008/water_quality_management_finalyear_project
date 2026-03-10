"""
data_logger.py
Water Quality Monitor – Data Logger
====================================
Dual-mode data collection:
  1. Serial mode  – reads CSV lines from ESP32 over USB/UART
  2. HTTP mode    – listens for JSON POSTs from ESP32 over Wi-Fi

All readings are timestamped and stored in a MySQL database.
Assumes XAMPP (MySQL on localhost:3306).

Dependencies:
    pip install pyserial mysql-connector-python flask

Usage:
    # Serial mode (default):
    python data_logger.py --mode serial --port COM3

    # HTTP server mode:
    python data_logger.py --mode http --http-port 5000
"""

import argparse
import logging
import re
import signal
import sys
import time
from datetime import datetime
from threading import Event

import mysql.connector
from mysql.connector import Error

# ─── Logging Setup ────────────────────────────────────────────────────────────
logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    handlers=[
        logging.StreamHandler(sys.stdout),
        logging.FileHandler("data_logger.log", encoding="utf-8"),
    ],
)
log = logging.getLogger(__name__)

# ─── Database Configuration (XAMPP defaults) ─────────────────────────────────
DB_CONFIG = {
    "host":     "localhost",
    "port":     3306,
    "user":     "root",          # XAMPP default
    "password": "",              # XAMPP default (empty)
    "database": "water_quality",
}

# ─── Serial Configuration ────────────────────────────────────────────────────
SERIAL_BAUD = 115200
SERIAL_TIMEOUT = 2   # seconds

# ─── Safety Thresholds (for console warnings) ────────────────────────────────
THRESHOLDS = {
    "temperature": (0.0,  35.0),   # °C
    "ph":          (6.5,   8.5),   # safe drinking water range
    "turbidity":   (0.0,   4.0),   # NTU (WHO guideline for drinking water)
}

# ─── Graceful Shutdown Event ─────────────────────────────────────────────────
stop_event = Event()


def signal_handler(sig, frame):
    """Handle CTRL+C for graceful shutdown."""
    log.info("Shutdown signal received. Exiting...")
    stop_event.set()


signal.signal(signal.SIGINT, signal_handler)
signal.signal(signal.SIGTERM, signal_handler)


# ══════════════════════════════════════════════════════════════════════════════
# DATABASE FUNCTIONS
# ══════════════════════════════════════════════════════════════════════════════

def get_db_connection():
    """Create and return a new MySQL connection."""
    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        if conn.is_connected():
            log.info("Connected to MySQL database '%s'.", DB_CONFIG["database"])
            return conn
    except Error as e:
        log.error("MySQL connection failed: %s", e)
        raise


def insert_reading(conn, temperature: float, ph: float, turbidity: float) -> bool:
    """
    Insert a single sensor reading into the database.

    Parameters
    ----------
    conn        : active MySQL connection
    temperature : °C value from DS18B20
    ph          : pH value (0–14)
    turbidity   : NTU value from turbidity sensor

    Returns True on success, False on failure.
    """
    sql = """
        INSERT INTO sensor_readings (temperature, ph, turbidity)
        VALUES (%s, %s, %s)
    """
    try:
        cursor = conn.cursor()
        cursor.execute(sql, (temperature, ph, turbidity))
        conn.commit()
        row_id = cursor.lastrowid
        log.info(
            "Saved reading #%d → Temp=%.2f°C | pH=%.2f | Turbidity=%.2f NTU",
            row_id, temperature, ph, turbidity,
        )
        check_thresholds(temperature, ph, turbidity)
        cursor.close()
        return True
    except Error as e:
        log.error("Failed to insert reading: %s", e)
        conn.rollback()
        return False


def check_thresholds(temperature: float, ph: float, turbidity: float):
    """Log console warnings when readings exceed safe thresholds."""
    values = {"temperature": temperature, "ph": ph, "turbidity": turbidity}
    for param, value in values.items():
        lo, hi = THRESHOLDS[param]
        if not (lo <= value <= hi):
            log.warning(
                "⚠  ALERT: %s = %.2f is outside safe range [%.1f – %.1f]",
                param.upper(), value, lo, hi,
            )


# ══════════════════════════════════════════════════════════════════════════════
# SERIAL MODE
# ══════════════════════════════════════════════════════════════════════════════

# Pattern: TEMP:24.50,PH:7.20,TURB:1.80
SERIAL_PATTERN = re.compile(
    r"TEMP:([-\d.]+),PH:([-\d.]+),TURB:([-\d.]+)", re.IGNORECASE
)


def parse_serial_line(line: str):
    """
    Parse a CSV line from the ESP32 serial output.
    Returns (temperature, ph, turbidity) floats or None on parse error.
    """
    match = SERIAL_PATTERN.search(line)
    if not match:
        return None
    try:
        return float(match.group(1)), float(match.group(2)), float(match.group(3))
    except ValueError:
        return None


def run_serial_mode(port: str):
    """
    Continuously read sensor data from ESP32 over serial port
    and store each valid reading into MySQL.
    """
    import serial  # imported here so HTTP-only users need not install pyserial

    log.info("Starting SERIAL mode on port %s @ %d baud...", port, SERIAL_BAUD)

    conn = get_db_connection()

    try:
        ser = serial.Serial(port, SERIAL_BAUD, timeout=SERIAL_TIMEOUT)
        log.info("Serial port %s opened.", port)
    except serial.SerialException as e:
        log.error("Cannot open serial port: %s", e)
        conn.close()
        sys.exit(1)

    try:
        while not stop_event.is_set():
            try:
                raw = ser.readline().decode("utf-8", errors="replace").strip()
            except serial.SerialException as e:
                log.error("Serial read error: %s", e)
                time.sleep(1)
                continue

            if not raw:
                continue

            log.debug("RAW: %s", raw)
            parsed = parse_serial_line(raw)

            if parsed:
                temp, ph, turb = parsed
                # Reconnect DB if connection dropped
                if not conn.is_connected():
                    log.warning("DB connection lost. Reconnecting...")
                    conn = get_db_connection()
                insert_reading(conn, temp, ph, turb)
            else:
                # Log non-data lines (boot messages, errors from ESP32, etc.)
                log.debug("Non-data line: %s", raw)

    finally:
        ser.close()
        conn.close()
        log.info("Serial port and DB connection closed.")


# ══════════════════════════════════════════════════════════════════════════════
# HTTP SERVER MODE
# ══════════════════════════════════════════════════════════════════════════════

def run_http_mode(http_port: int):
    """
    Start a lightweight Flask HTTP server.
    Accepts JSON POST from ESP32 and stores readings in MySQL.

    Expected JSON body:
        { "temperature": 24.5, "ph": 7.2, "turbidity": 1.8 }
    """
    try:
        from flask import Flask, request, jsonify
    except ImportError:
        log.error("Flask is required for HTTP mode. Install with: pip install flask")
        sys.exit(1)

    app = Flask(__name__)
    # Shared DB connection (thread-safe pool alternative for simple use)
    db_conn = get_db_connection()

    @app.route("/data", methods=["POST"])
    def receive_data():
        nonlocal db_conn
        payload = request.get_json(force=True, silent=True)

        if not payload:
            return jsonify({"status": "error", "message": "Invalid JSON"}), 400

        try:
            temperature = float(payload["temperature"])
            ph          = float(payload["ph"])
            turbidity   = float(payload["turbidity"])
        except (KeyError, ValueError) as e:
            return jsonify({"status": "error", "message": str(e)}), 422

        # Reconnect if needed
        if not db_conn.is_connected():
            log.warning("DB reconnecting...")
            db_conn = get_db_connection()

        success = insert_reading(db_conn, temperature, ph, turbidity)
        if success:
            return jsonify({"status": "ok"}), 200
        else:
            return jsonify({"status": "error", "message": "DB insert failed"}), 500

    @app.route("/health", methods=["GET"])
    def health():
        return jsonify({"status": "running", "timestamp": datetime.utcnow().isoformat()}), 200

    log.info("Starting HTTP server on port %d...", http_port)
    # Use_reloader=False to avoid duplicate DB connections in debug mode
    app.run(host="0.0.0.0", port=http_port, debug=False, use_reloader=False)


# ══════════════════════════════════════════════════════════════════════════════
# ENTRY POINT
# ══════════════════════════════════════════════════════════════════════════════

def main():
    parser = argparse.ArgumentParser(
        description="Water Quality Data Logger – Serial or HTTP mode"
    )
    parser.add_argument(
        "--mode",
        choices=["serial", "http"],
        default="serial",
        help="Data collection mode (default: serial)",
    )
    parser.add_argument(
        "--port",
        default="COM3",
        help="Serial port for ESP32 (e.g. COM3, /dev/ttyUSB0). Used in serial mode.",
    )
    parser.add_argument(
        "--http-port",
        type=int,
        default=5000,
        help="TCP port for the HTTP listener (default: 5000). Used in http mode.",
    )
    args = parser.parse_args()

    if args.mode == "serial":
        run_serial_mode(args.port)
    elif args.mode == "http":
        run_http_mode(args.http_port)


if __name__ == "__main__":
    main()
