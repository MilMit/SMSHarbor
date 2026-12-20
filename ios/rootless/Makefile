THEOS_PACKAGE_SCHEME = rootless
TARGET := iphone:clang:latest:15.0
ARCHS := arm64 arm64e

include $(THEOS)/makefiles/common.mk

TOOL_NAME = smsharbord
smsharbord_FILES = ../daemon/main.m ../daemon/SHHttpClient.m ../sms-engine/SHSmsEngine.m ../gateway-core/sh_sms_reader.c ../ipc/sh_ipc.c
smsharbord_FRAMEWORKS = Foundation CoreFoundation CoreTelephony
smsharbord_LIBRARIES = sqlite3
smsharbord_CODESIGN_FLAGS = -S../rootful/entitlements.plist
smsharbord_CFLAGS = -fobjc-arc -Wall -Wextra

include $(THEOS_MAKE_PATH)/tool.mk
