#!/bin/bash
# 运维中心采集入口：实际逻辑在 collect.py
exec /usr/bin/python3 /opt/dashboard/collect.py
