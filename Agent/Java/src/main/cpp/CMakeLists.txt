cmake_minimum_required(VERSION 3.20)

# --- WYMUSZENIE POPRAWNEGO TOOLSETU MSVC 14.44.35207 ---
set(_REMOTEACCESOR_DEFAULT_MSVC_PATH "C:/Program Files (x86)/Microsoft Visual Studio/2022/BuildTools/VC/Tools/MSVC/14.44.35207")
set(REMOTEACCESOR_MSVC_PATH "${_REMOTEACCESOR_DEFAULT_MSVC_PATH}" CACHE PATH "Ścieżka do katalogu MSVC używanego przez RemoteAccesor")
set(VS_MSVC_PATH "${REMOTEACCESOR_MSVC_PATH}")

# Wymuś toolset Visual Studio 2022 (v143)
set(CMAKE_GENERATOR_TOOLSET "v143" CACHE STRING "" FORCE)
set(CMAKE_VS_PLATFORM_TOOLSET "v143" CACHE STRING "" FORCE)

# Nadpisz ścieżki używane przez MSBuild (to naprawia error MSB8070)
set(CMAKE_VS_GLOBALS
    "VCToolsInstallDir=${VS_MSVC_PATH}/"
    "VCTargetsPath=C:/Program Files (x86)/Microsoft Visual Studio/2022/BuildTools/MSBuild/Microsoft/VC/v170/"
)

if(NOT WIN32)
    message(FATAL_ERROR "RemoteAccesor custom actions can only be built on Windows.")
endif()

project(RemoteAccesorCustomActions LANGUAGES CXX)

add_library(RemoteAccesor.CustomActions SHARED CustomActions.cpp)

target_compile_features(RemoteAccesor.CustomActions PRIVATE cxx_std_17)

target_compile_definitions(
    RemoteAccesor.CustomActions
    PRIVATE
        WIN32
        _WINDOWS
        _USRDLL
        REMOTEACCESOR_CUSTOMACTIONS_EXPORTS
        _WIN32_WINNT=0x0601
        UNICODE
        _UNICODE
)

target_link_libraries(
    RemoteAccesor.CustomActions
    PRIVATE
        Winhttp
        Msi
        Shell32
        Advapi32
)

set_target_properties(
    RemoteAccesor.CustomActions
    PROPERTIES
        OUTPUT_NAME "RemoteAccesor.CustomActions"
)

if(MSVC)
    target_compile_options(RemoteAccesor.CustomActions PRIVATE /permissive- /W3)
    set_property(TARGET RemoteAccesor.CustomActions PROPERTY MSVC_RUNTIME_LIBRARY "MultiThreaded$<$<CONFIG:Debug>:Debug>DLL")
endif()

if(DEFINED REMOTEACCESOR_OUTPUT_DIR)
    set(output_dir "${REMOTEACCESOR_OUTPUT_DIR}")
    foreach(config IN ITEMS Debug Release RelWithDebInfo MinSizeRel)
        set_target_properties(
            RemoteAccesor.CustomActions
            PROPERTIES
                RUNTIME_OUTPUT_DIRECTORY_${config} "${output_dir}"
                LIBRARY_OUTPUT_DIRECTORY_${config} "${output_dir}"
                ARCHIVE_OUTPUT_DIRECTORY_${config} "${output_dir}"
        )
    endforeach()
    set_target_properties(
        RemoteAccesor.CustomActions
        PROPERTIES
            RUNTIME_OUTPUT_DIRECTORY "${output_dir}"
            LIBRARY_OUTPUT_DIRECTORY "${output_dir}"
            ARCHIVE_OUTPUT_DIRECTORY "${output_dir}"
    )
endif()

#UWAGA: ŚCIEŻKĘ można nadpisać zmienną REMOTEACCESOR_MSVC_PATH lub parametrem -DREMOTEACCESOR_MSVC_PATH=...
